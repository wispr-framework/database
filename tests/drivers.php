<?php

declare(strict_types=1);

/**
 * The same battery, against real servers.
 *
 * SQLite is the default and the other suites cover it. MySQL and PostgreSQL
 * differ in exactly the places that matter — identifier quoting, booleans,
 * auto-increment, limit/offset — so each server gets the same claims run against
 * it. Unset DSNs mean "no server here": the suite skips, it does not fail, so CI
 * without a service stays green.
 *
 * Run:
 *   WISPR_TEST_MYSQL_DSN='mysql:host=127.0.0.1;dbname=wispr_test;charset=utf8mb4' \
 *   WISPR_TEST_MYSQL_USER=wispr WISPR_TEST_MYSQL_PASSWORD=wispr \
 *   WISPR_TEST_PGSQL_DSN='pgsql:host=127.0.0.1;dbname=wispr_test' \
 *   WISPR_TEST_PGSQL_USER=wispr WISPR_TEST_PGSQL_PASSWORD=wispr \
 *   php packages/database/tests/drivers.php
 */

require __DIR__ . '/bootstrap.php';

use Wispr\Database\Connection;
use Wispr\Database\DatabaseError;
use Wispr\Database\Uuid;
use Wispr\Database\Ulid;

$harness = new Harness();

/** @param Connection $db */
$battery = static function (Connection $db) use ($harness): void {
    $table = 'drivers_check';

    $db->schema()->dropIfExists($table);

    $db->schema()->create($table, static function ($t): void {
        $t->id();
        $t->uuid('public_id');
        $t->ulid('stream');
        $t->string('desk', 16);
        $t->integer('seats');
        $t->boolean('active');
        $t->timestamp('starts_at');
    });

    $harness->ok('the table is reported as existing', $db->schema()->has($table));

    $uuid = Uuid::v7();
    $ulid = Ulid::generate();

    $id = $db->table($table)->insert([
        'public_id' => $uuid,
        'stream' => $ulid,
        'desk' => 'A-12',
        'seats' => 2,
        'active' => true,
        'starts_at' => '2026-12-08 09:00:00',
    ]);

    $harness->ok('insert returns the generated id', $id > 0);

    $row = $db->table($table)->where('desk', 'A-12')->first();

    $harness->ok('the row comes back', $row !== null);
    $harness->ok('the uuid round-trips', ($row['public_id'] ?? null) === $uuid);
    $harness->ok('the ulid round-trips', ($row['stream'] ?? null) === $ulid);
    $harness->ok('an integer stays an integer', ($row['seats'] ?? null) == 2);
    $harness->ok('a boolean reads back as true', in_array($row['active'] ?? null, [true, 1, '1'], true));

    $db->table($table)->insert([
        'public_id' => Uuid::v7(),
        'stream' => Ulid::generate(),
        'desk' => 'B-03',
        'seats' => 5,
        'active' => false,
        'starts_at' => '2026-12-08 14:00:00',
    ]);

    $harness->ok('count sees both rows', $db->table($table)->count() === 2);

    $desks = array_column(
        $db->table($table)->select('desk')->orderBy('desk', \SortDirection::Descending)->get(),
        'desk',
    );

    $harness->ok('descending order is descending', $desks === ['B-03', 'A-12']);

    $page = $db->table($table)->select('desk')->orderBy('desk')->limit(1, 1)->get();

    $harness->ok('limit and offset page correctly', ($page[0]['desk'] ?? null) === 'B-03');

    $harness->ok('update touches one row', $db->table($table)->where('desk', 'A-12')->update(['seats' => 9]) === 1);
    $harness->ok('the update landed', ($db->table($table)->where('desk', 'A-12')->first()['seats'] ?? null) == 9);

    try {
        $db->table($table)->where('desk = 1 OR 1', 'x')->get();
        $harness->ok('an identifier carrying a condition is refused', false);
    } catch (DatabaseError $e) {
        $harness->ok('an identifier carrying a condition is refused', $e->errorCode === 'E_SQL_IDENTIFIER');
    }

    try {
        $db->transaction(static function (Connection $db) use ($table): void {
            $db->table($table)->insert([
                'public_id' => Uuid::v7(),
                'stream' => Ulid::generate(),
                'desk' => 'ROLLBACK',
                'seats' => 1,
                'active' => true,
                'starts_at' => '2026-12-08 10:00:00',
            ]);

            throw new \RuntimeException('undo it');
        });
    } catch (\RuntimeException) {
        // expected
    }

    $harness->ok('a rolled back insert leaves no row', $db->table($table)->where('desk', 'ROLLBACK')->count() === 0);

    $harness->ok('delete reports what it removed', $db->table($table)->where('desk', 'B-03')->delete() === 1);

    $db->schema()->dropIfExists($table);

    $harness->ok('the table is gone', $db->schema()->has($table) === false);
};

$servers = [
    'sqlite' => [static fn (): Connection => Connection::sqlite()],
    'mysql' => [static function (): ?Connection {
        $dsn = getenv('WISPR_TEST_MYSQL_DSN');

        return is_string($dsn) && $dsn !== ''
            ? Connection::open($dsn, getenv('WISPR_TEST_MYSQL_USER') ?: null, getenv('WISPR_TEST_MYSQL_PASSWORD') ?: null)
            : null;
    }],
    'pgsql' => [static function (): ?Connection {
        $dsn = getenv('WISPR_TEST_PGSQL_DSN');

        return is_string($dsn) && $dsn !== ''
            ? Connection::open($dsn, getenv('WISPR_TEST_PGSQL_USER') ?: null, getenv('WISPR_TEST_PGSQL_PASSWORD') ?: null)
            : null;
    }],
];

foreach ($servers as $name => [$factory]) {
    echo "\n== {$name} ==\n";

    $db = $factory();

    if ($db === null) {
        echo "  skipped: no DSN in the environment\n";

        continue;
    }

    $harness->ok("{$name}: the driver reports itself", $db->driver() === $name);
    $battery($db);
}

exit($harness->report());
