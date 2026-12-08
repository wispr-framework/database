<?php

declare(strict_types=1);

/**
 * The migrator contract: filename order, a ledger that never records a failed
 * migration, and a rollback that reverses exactly the last applied steps.
 *
 * Run: php8.6 packages/database/tests/migrator.php
 */

use Wispr\Database\Connection;
use Wispr\Database\DatabaseError;
use Wispr\Database\Migrator;

require __DIR__ . '/bootstrap.php';

$h = new Harness();

$directory = sys_get_temp_dir() . '/wispr_migrations_' . bin2hex(random_bytes(6));

if (!mkdir($directory, 0o700)) {
    throw new RuntimeException('Cannot create the migration fixture directory.');
}

$write = static function (string $name, string $contents) use ($directory): void {
    file_put_contents($directory . '/' . $name . '.php', $contents);
};

$cleanup = static function (string $path): void {
    foreach (glob($path . '/*.php') ?: [] as $file) {
        unlink($file);
    }

    @rmdir($path);
};

$write('2026_12_08_000001_create_bookings', <<<'PHP'
<?php

declare(strict_types=1);

use Wispr\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        $db->schema()->create('bookings', static function ($table): void {
            $table->id();
            $table->string('reference');
            $table->unique('reference');
        });
    },
    'down' => static function (Connection $db): void {
        $db->schema()->dropIfExists('bookings');
    },
];
PHP);

$write('2026_12_08_000002_create_tickets', <<<'PHP'
<?php

declare(strict_types=1);

use Wispr\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        $db->schema()->create('tickets', static function ($table): void {
            $table->id();
            $table->string('code');
        });
    },
    'down' => static function (Connection $db): void {
        $db->schema()->dropIfExists('tickets');
    },
];
PHP);

$first = '2026_12_08_000001_create_bookings';
$second = '2026_12_08_000002_create_tickets';

$db = Connection::sqlite();
$migrator = new Migrator($db, $directory);

echo "pending and applied\n";
$h->ok('pending() lists both files', $migrator->pending() === [$first, $second]);
$h->ok('applied() is empty before the first migrate', $migrator->applied() === []);

echo "\nmigrate\n";
$h->ok('migrate() applies in filename order', $migrator->migrate() === [$first, $second]);
$h->ok('both tables exist', $db->schema()->has('bookings') && $db->schema()->has('tickets'));
$h->ok('pending() is empty afterwards', $migrator->pending() === []);
$h->ok('applied() lists them in order', $migrator->applied() === [$first, $second]);
$h->ok('migrate() again applies nothing', $migrator->migrate() === []);
$h->ok('applied() did not gain a duplicate', $migrator->applied() === [$first, $second]);

echo "\nrollback\n";
$h->ok('rollback() reverses the newest migration', $migrator->rollback() === [$second]);
$h->ok('the newest table is gone', !$db->schema()->has('tickets'));
$h->ok('the older table is untouched', $db->schema()->has('bookings'));
$h->ok('applied() lost only the newest', $migrator->applied() === [$first]);
$h->ok('rollback(5) stops when the history is empty', $migrator->rollback(5) === [$first]);
$h->ok('pending() lists both again', $migrator->pending() === [$first, $second]);

try {
    $migrator->rollback();
    $h->ok('rollback() with nothing applied is refused', false);
} catch (DatabaseError $e) {
    $h->ok(
        'rollback() with nothing applied is E_NOTHING_TO_ROLLBACK',
        $e->errorCode === DatabaseError::NOTHING_TO_ROLLBACK && $e->fix !== '',
    );
}

echo "\na full round trip\n";
$migrator->migrate();
$h->ok('rollback(2) returns both, newest first', $migrator->rollback(2) === [$second, $first]);
$h->ok('both tables are gone', !$db->schema()->has('bookings') && !$db->schema()->has('tickets'));
$h->ok('applied() is empty again', $migrator->applied() === []);

echo "\na failed migration leaves no trace\n";
$failing = sys_get_temp_dir() . '/wispr_migrations_fail_' . bin2hex(random_bytes(6));

if (!mkdir($failing, 0o700)) {
    throw new RuntimeException('Cannot create the failing migration fixture directory.');
}

file_put_contents($failing . '/2026_12_08_000001_doomed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Wispr\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        $db->schema()->create('doomed', static function ($table): void {
            $table->id();
        });

        throw new RuntimeException('the migration gave up');
    },
    'down' => static function (Connection $db): void {
        $db->schema()->dropIfExists('doomed');
    },
];
PHP);

$broken = new Migrator($db, $failing);

try {
    $broken->migrate();
    $h->ok('a failing up() is reported', false);
} catch (DatabaseError $e) {
    $h->ok(
        'a failing up() is E_MIGRATION_FAILED with a fix',
        $e->errorCode === DatabaseError::MIGRATION_FAILED && $e->fix !== '',
    );
}

$h->ok('the failed migration is not recorded', $broken->applied() === []);
$h->ok('its DDL was rolled back', !$db->schema()->has('doomed'));
$h->ok('it is still pending', $broken->pending() === ['2026_12_08_000001_doomed']);

$cleanup($failing);
$cleanup($directory);

exit($h->report());
