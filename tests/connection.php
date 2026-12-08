<?php

declare(strict_types=1);

/**
 * The connection contract: driver detection, the forced PDO flags, and the
 * transaction boundary.
 *
 * Run: php8.6 packages/database/tests/connection.php
 */

use Wispr\Database\Connection;
use Wispr\Database\DatabaseError;
use Wispr\Database\Query;
use Wispr\Database\Schema;

require __DIR__ . '/bootstrap.php';

$h = new Harness();

echo "connection\n";
$db = Connection::sqlite();
$h->ok('sqlite() selects the sqlite driver', $db->driver() === 'sqlite');
$h->ok('pdo() exposes the wrapped handle', $db->pdo() instanceof PDO);
$h->ok('table() returns a query builder', $db->table('bookings') instanceof Query);
$h->ok('schema() returns a schema builder', $db->schema() instanceof Schema);
$h->ok('identifiers are quoted per driver', $db->quoteIdentifier('bookings') === '"bookings"');

$h->throws(
    'an unsupported DSN driver is refused',
    static fn () => Connection::open('oracle:host=db'),
    DatabaseError::class,
);

try {
    Connection::open('oracle:host=db');
    $h->ok('the refusal is E_SQL_DRIVER', false);
} catch (DatabaseError $e) {
    $h->ok(
        'the refusal is E_SQL_DRIVER and carries a fix',
        $e->errorCode === 'E_SQL_DRIVER' && $e->fix !== '',
    );
}

echo "\ntransactions\n";
$db->schema()->create('entries', static function ($table): void {
    $table->id();
    $table->string('label');
});

$db->transaction(static function (Connection $connection): void {
    $connection->table('entries')->insert(['label' => 'committed']);
});
$h->ok('a successful transaction commits', $db->table('entries')->count() === 1);
$h->ok('transaction() returns the callback result', $db->transaction(static fn (): int => 42) === 42);

$caught = null;

try {
    $db->transaction(static function (Connection $connection): void {
        $connection->table('entries')->insert(['label' => 'rolled back']);
        throw new RuntimeException('boom');
    });
} catch (RuntimeException $e) {
    $caught = $e->getMessage();
}

$h->ok('a throwing transaction is rolled back', $db->table('entries')->count() === 1);
$h->ok('the original exception is rethrown', $caught === 'boom');

$db->transaction(static function (Connection $connection): void {
    $connection->table('entries')->insert(['label' => 'outer']);

    $connection->transaction(static function (Connection $nested): void {
        $nested->table('entries')->insert(['label' => 'inner']);
    });
});
$h->ok('a nested transaction reuses the open one', $db->table('entries')->count() === 3);

$db->transaction(static function (Connection $connection): void {
    $connection->table('entries')->insert(['label' => 'kept']);

    try {
        $connection->transaction(static function (Connection $nested): void {
            $nested->table('entries')->insert(['label' => 'discarded']);
            throw new RuntimeException('inner');
        });
    } catch (RuntimeException) {
        // The outer transaction decides the outcome.
    }
});
$h->ok('a nested failure rolls back only its savepoint', $db->table('entries')->count() === 4);
$h->ok(
    'the discarded nested row is gone',
    !in_array('discarded', $db->table('entries')->pluck('label'), true),
);

echo "\nerror catalogue\n";
try {
    $db->table('entries; DROP TABLE entries')->get();
    $h->ok('a hostile identifier is E_SQL_IDENTIFIER', false);
} catch (DatabaseError $e) {
    $h->ok(
        'a hostile identifier is E_SQL_IDENTIFIER with a fix',
        $e->errorCode === DatabaseError::IDENTIFIER && $e->fix !== '',
    );
}
$h->ok('the table is still there', $db->schema()->has('entries'));

exit($h->report());
