<?php

declare(strict_types=1);

/**
 * The schema contract: the columns a definition produces, the constraints it
 * carries, and the identifiers it refuses.
 *
 * Run: php8.6 packages/database/tests/schema.php
 */

use Wispr\Database\Connection;
use Wispr\Database\DatabaseError;
use Wispr\Database\Table;

require __DIR__ . '/bootstrap.php';

$h = new Harness();

$db = Connection::sqlite();
$schema = $db->schema();

echo "create\n";
$h->ok('has() is false before the table exists', !$schema->has('rooms'));

$schema->create('rooms', static function (Table $table): void {
    $table->id();
    $table->string('name', 50);
    $table->string('status', 20)->default("it's open");
    $table->integer('capacity')->default(2);
    $table->boolean('active')->default(true);
    $table->text('note')->nullable();
    $table->timestamp('opens_at')->nullable();
    $table->timestamps();
    $table->unique('name');
    $table->index('status');
});

$h->ok('create() registers the table', $schema->has('rooms'));

echo "\ncolumns and defaults\n";
$first = $db->table('rooms')->insert(['name' => 'Ada']);
$second = $db->table('rooms')->insert(['name' => 'Grace']);
$h->ok('id() auto-increments from 1', $first === 1 && $second === 2);

$row = $db->table('rooms')->where('id', $first)->first();
$h->ok('a string default is quoted and applied', ($row['status'] ?? null) === "it's open");
$h->ok('an integer default is applied', ($row['capacity'] ?? null) === 2);
$h->ok('a boolean default is stored as 1/0', ($row['active'] ?? null) === 1);
$h->ok('a nullable column defaults to null', ($row['note'] ?? null) === null);
$h->ok('timestamps() creates nullable created_at and updated_at', ($row['created_at'] ?? null) === null && ($row['updated_at'] ?? null) === null);

$db->table('rooms')->insert(['name' => 'Alan', 'note' => null, 'opens_at' => '2026-12-08 09:00:00']);
$h->ok('a nullable column accepts an explicit null', $db->table('rooms')->where('name', 'Alan')->count() === 1);

$db->table('rooms')->insert(['name' => 'Closed', 'active' => false]);
$h->ok('a boolean binds as a boolean', $db->table('rooms')->where('active', true)->count() === 3);
$h->ok('false round-trips through a bound boolean', $db->table('rooms')->where('active', false)->count() === 1);

echo "\nconstraints\n";
$h->throws(
    'a unique constraint rejects a duplicate',
    static fn () => $db->table('rooms')->insert(['name' => 'Ada']),
    PDOException::class,
);
$h->throws(
    'a NOT NULL column rejects a missing value',
    static fn () => $db->table('rooms')->insert(['status' => 'open', 'capacity' => 1, 'active' => 1]),
    PDOException::class,
);

$indexes = $db->pdo()
    ->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'rooms'")
    ->fetchAll(PDO::FETCH_COLUMN);
$h->ok('unique() creates a unique index', in_array('rooms_name_unique', $indexes, true));
$h->ok('index() creates a plain index', in_array('rooms_status_index', $indexes, true));

echo "\nrefusals\n";
$h->throws(
    'a hostile table name is refused',
    static fn () => $schema->create('rooms; DROP TABLE rooms', static function (Table $table): void {
        $table->id();
    }),
    DatabaseError::class,
);

try {
    $schema->create('rooms; DROP TABLE rooms', static function (Table $table): void {
        $table->id();
    });
    $h->ok('the refusal is E_SQL_IDENTIFIER', false);
} catch (DatabaseError $e) {
    $h->ok('the refusal is E_SQL_IDENTIFIER', $e->errorCode === DatabaseError::IDENTIFIER);
}

$h->throws(
    'has() refuses a hostile table name too',
    static fn () => $schema->has('rooms; DROP TABLE rooms'),
    DatabaseError::class,
);
$h->throws(
    'a table with no columns is refused',
    static fn () => $schema->create('empty_rooms', static function (Table $table): void {
    }),
    LogicException::class,
);
$h->throws(
    'nullable() before any column is refused',
    static fn () => $schema->create('bad_rooms', static function (Table $table): void {
        $table->nullable();
    }),
    LogicException::class,
);
$h->throws(
    'an index with no columns is refused',
    static fn () => $schema->create('bad_rooms', static function (Table $table): void {
        $table->id();
        $table->unique();
    }),
    InvalidArgumentException::class,
);

$h->ok('the rooms table survived every refusal', $schema->has('rooms'));

echo "\ndrop\n";
$schema->dropIfExists('rooms');
$h->ok('dropIfExists() removes the table', !$schema->has('rooms'));

$threw = false;

try {
    $schema->dropIfExists('rooms');
} catch (Throwable) {
    $threw = true;
}

$h->ok('dropIfExists() on a missing table is quiet', !$threw);

exit($h->report());
