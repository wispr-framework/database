<?php

declare(strict_types=1);

/**
 * The security claims, tested directly.
 *
 * The other suites cover what the package does; this one covers what it must
 * refuse. A query builder is only worth its weight if the caller cannot reach
 * the SQL string, so each refusal is a claim with a test.
 *
 * Run: php packages/database/tests/security.php
 */

require __DIR__ . '/bootstrap.php';

use Wispr\Database\Connection;
use Wispr\Database\DatabaseError;

$harness = new Harness();

$db = Connection::sqlite();
$db->schema()->create('bookings', static function ($table): void {
    $table->id();
    $table->string('reference', 32);
    $table->integer('seats');
});

$db->table('bookings')->insert(['reference' => 'BK-1', 'seats' => 2]);

echo "identifiers cannot carry sql\n";

$refused = static function (Connection $db, string $table, ?string $column) use ($harness): void {
    try {
        if ($column === null) {
            $db->table($table)->get();
        } else {
            $db->table($table)->where($column, 'x')->get();
        }

        $harness->ok('refused: ' . ($column ?? $table), false);
    } catch (DatabaseError $e) {
        $harness->ok('refused: ' . ($column ?? $table), $e->errorCode === 'E_SQL_IDENTIFIER');
    }
};

$refused($db, 'bookings; DROP TABLE bookings', null);
$refused($db, 'bookings', 'reference = 1 OR 1');
$refused($db, 'bookings', 'reference" --');
$refused($db, 'bookings`', null);

$harness->ok('the table is still there', $db->table('bookings')->count() === 1);

echo "\nvalues are always bound\n";

$payload = "'; DROP TABLE bookings; --";
$db->table('bookings')->insert(['reference' => $payload, 'seats' => 1]);
$row = $db->table('bookings')->where('reference', $payload)->first();
$harness->ok('a statement-shaped value round-trips unchanged', ($row['reference'] ?? null) === $payload);
$harness->ok('a statement-shaped value inserts nothing twice', $db->table('bookings')->count() === 2);

$tricky = 'why ? because ?';
$db->table('bookings')->insert(['reference' => $tricky, 'seats' => 3]);
$found = $db->table('bookings')->where('reference', $tricky)->where('seats', 3)->first();
$harness->ok('a value holding placeholders stays a value', ($found['reference'] ?? null) === $tricky);

$harness->ok(
    'a newline and an emoji survive the round trip',
    ($db->table('bookings')->where('reference', "line\nbreak 🎯")->first() === null)
    && (static function (Connection $db): bool {
        $db->table('bookings')->insert(['reference' => "line\nbreak 🎯", 'seats' => 1]);

        return ($db->table('bookings')->where('reference', "line\nbreak 🎯")->first()['reference'] ?? null) === "line\nbreak 🎯";
    })($db),
);

echo "\na nested failure does not take the outer work down\n";

$db->transaction(static function (Connection $db): void {
    $db->table('bookings')->insert(['reference' => 'OUTER', 'seats' => 1]);

    try {
        $db->transaction(static function (Connection $db): void {
            $db->table('bookings')->insert(['reference' => 'INNER', 'seats' => 1]);
            throw new \RuntimeException('boom');
        });
    } catch (\RuntimeException) {
        // Swallowed on purpose: the savepoint must have undone only the inner block.
    }

    $db->table('bookings')->insert(['reference' => 'AFTER', 'seats' => 1]);
});

$harness->ok('the outer transaction committed', $db->table('bookings')->where('reference', 'OUTER')->count() === 1);
$harness->ok('the nested block was undone', $db->table('bookings')->where('reference', 'INNER')->count() === 0);
$harness->ok('work after the nested failure survived', $db->table('bookings')->where('reference', 'AFTER')->count() === 1);

echo "\nthe connection refuses to be softened\n";

try {
    Connection::open('oracle:host=x');
    $harness->ok('an unknown driver is refused', false);
} catch (DatabaseError $e) {
    $harness->ok('an unknown driver is refused', $e->errorCode === 'E_SQL_DRIVER');
}

$softened = Connection::open('sqlite::memory:', null, null, [
    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT,
]);

$threw = false;

try {
    $softened->pdo()->query('SELECT * FROM a_table_that_does_not_exist');
} catch (\PDOException) {
    $threw = true;
}

$harness->ok('an options array cannot turn errors silent', $threw);

exit($harness->report());
