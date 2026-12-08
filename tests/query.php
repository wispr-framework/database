<?php

declare(strict_types=1);

/**
 * The query builder contract: bound values, identifier checks, and a statement
 * that is rebuilt on every call rather than consumed.
 *
 * Run: php8.6 packages/database/tests/query.php
 */

use Wispr\Database\Connection;
use Wispr\Database\DatabaseError;
use Wispr\Database\Table;

require __DIR__ . '/bootstrap.php';

$h = new Harness();

$db = Connection::sqlite();
$db->schema()->create('bookings', static function (Table $table): void {
    $table->id();
    $table->string('reference', 40);
    $table->string('guest');
    $table->integer('seats');
    $table->timestamp('starts_at');
    $table->text('note')->nullable();
    $table->unique('reference');
});

echo "insert and read\n";
$id = $db->table('bookings')->insert([
    'reference' => 'BK-1',
    'guest' => 'Ada',
    'seats' => 2,
    'starts_at' => '2026-12-10 09:00:00',
]);
$h->ok('insert() returns the generated id', $id === 1);

$db->table('bookings')->insert([
    'reference' => 'BK-2',
    'guest' => 'Grace',
    'seats' => 4,
    'starts_at' => '2026-12-09 09:00:00',
    'note' => 'window seat',
]);
$db->table('bookings')->insert([
    'reference' => 'BK-3',
    'guest' => 'Alan',
    'seats' => 2,
    'starts_at' => '2026-12-11 09:00:00',
]);
$db->table('bookings')->insert([
    'reference' => 'BK-4',
    'guest' => 'Edsger',
    'seats' => 1,
    'starts_at' => '2026-12-08 09:00:00',
    'note' => 'vegetarian',
]);

$rows = $db->table('bookings')->get();
$h->ok('get() returns every row', count($rows) === 4);
$h->ok('rows are associative arrays', is_string($rows[0]['reference'] ?? null));
$h->ok('first() returns the first row', ($db->table('bookings')->first()['guest'] ?? null) === 'Ada');
$h->ok('count() counts matching rows', $db->table('bookings')->count() === 4);
$h->ok(
    'pluck() returns one column in row order',
    $db->table('bookings')->pluck('reference') === ['BK-1', 'BK-2', 'BK-3', 'BK-4'],
);
$h->ok('select() narrows the columns', array_keys($db->table('bookings')->select('guest', 'seats')->first() ?? []) === ['guest', 'seats']);

echo "\nfilters and order\n";
$h->ok('where() filters on a bound value', $db->table('bookings')->where('seats', 2)->count() === 2);
$h->ok(
    'two where() calls are ANDed',
    $db->table('bookings')->where('seats', 2)->where('guest', 'Ada')->count() === 1,
);
$h->ok('where(column, null) becomes IS NULL', $db->table('bookings')->where('note', null)->count() === 2);
$h->ok(
    'whereIn() matches the list',
    $db->table('bookings')->whereIn('reference', ['BK-2', 'BK-4'])->pluck('reference') === ['BK-2', 'BK-4'],
);
$h->ok('whereIn() with an empty list matches nothing', $db->table('bookings')->whereIn('reference', [])->count() === 0);
$h->ok(
    'orderBy() ascending',
    ($db->table('bookings')->orderBy('starts_at')->first()['reference'] ?? null) === 'BK-4',
);
$h->ok(
    'orderBy() descending',
    ($db->table('bookings')->orderBy('starts_at', SortDirection::Descending)->first()['reference'] ?? null) === 'BK-3',
);
$h->ok(
    'limit() caps and offset() skips',
    $db->table('bookings')->limit(2)->pluck('reference') === ['BK-1', 'BK-2']
        && $db->table('bookings')->limit(2, 2)->pluck('reference') === ['BK-3', 'BK-4'],
);
$h->ok('count() ignores limit()', $db->table('bookings')->limit(1)->count() === 4);

echo "\nwrites\n";
$h->ok(
    'update() reports the affected row count',
    $db->table('bookings')->where('reference', 'BK-1')->update(['seats' => 3]) === 1,
);
$h->ok('the update is visible', $db->table('bookings')->where('reference', 'BK-1')->first()['seats'] === 3);
$h->ok('update() without where() affects every row', $db->table('bookings')->update(['seats' => 9]) === 4);
$h->ok(
    'delete() reports the affected row count',
    $db->table('bookings')->where('reference', 'BK-4')->delete() === 1,
);
$h->ok('the deleted row is gone', $db->table('bookings')->where('reference', 'BK-4')->first() === null);
$h->ok('the other rows are untouched', $db->table('bookings')->count() === 3);

echo "\nvalues round-trip unchanged\n";
$special = "O'Brien wrote \"this\"\nsecond line 🎟️";
$db->table('bookings')->insert([
    'reference' => 'BK-SPECIAL',
    'guest' => 'Quote',
    'seats' => 1,
    'starts_at' => '2026-12-12 09:00:00',
    'note' => $special,
]);
$stored = $db->table('bookings')->where('reference', 'BK-SPECIAL')->first()['note'] ?? null;
$h->ok('quotes, newline and emoji survive exactly', $stored === $special);

echo "\nquery reuse\n";
$query = $db->table('bookings');
$before = count($query->get());
$db->table('bookings')->insert([
    'reference' => 'BK-REUSE',
    'guest' => 'Same',
    'seats' => 1,
    'starts_at' => '2026-12-13 09:00:00',
]);
$h->ok('get() does not consume the builder', count($query->get()) === $before + 1);

echo "\ninsertMany\n";
$inserted = $db->table('bookings')->insertMany([
    [
        'reference' => 'BK-5',
        'guest' => 'Linus',
        'seats' => 1,
        'starts_at' => '2026-12-14 09:00:00',
    ],
    [
        'reference' => 'BK-6',
        'guest' => 'Margaret',
        'seats' => 2,
        'starts_at' => '2026-12-15 09:00:00',
    ],
]);
$h->ok('insertMany() reports two rows', $inserted === 2);
$h->ok('insertMany() rows are present', $db->table('bookings')->whereIn('reference', ['BK-5', 'BK-6'])->count() === 2);
$h->throws(
    'insertMany() refuses rows with different columns',
    static fn () => $db->table('bookings')->insertMany([
        ['reference' => 'BK-7', 'guest' => 'One', 'seats' => 1, 'starts_at' => '2026-12-16 09:00:00'],
        ['reference' => 'BK-8'],
    ]),
    InvalidArgumentException::class,
);
$h->ok('insertMany([]) is a no-op', $db->table('bookings')->insertMany([]) === 0);

echo "\nidentifiers are not SQL\n";
try {
    $db->table('bookings; DROP TABLE bookings')->get();
    $h->ok('a hostile table name is refused', false);
} catch (DatabaseError $e) {
    $h->ok(
        'a hostile table name is E_SQL_IDENTIFIER',
        $e->errorCode === DatabaseError::IDENTIFIER && $e->fix !== '',
    );
}
$h->ok('the table still exists after the attempt', $db->schema()->has('bookings'));

try {
    $db->table('bookings')->where('guest" = "x', 'Ada')->get();
    $h->ok('a hostile column name is refused', false);
} catch (DatabaseError $e) {
    $h->ok('a hostile column name is E_SQL_IDENTIFIER', $e->errorCode === DatabaseError::IDENTIFIER);
}

try {
    $db->table('bookings')->orderBy('guest; DROP TABLE bookings')->get();
    $h->ok('a hostile order column is refused', false);
} catch (DatabaseError $e) {
    $h->ok('a hostile order column is E_SQL_IDENTIFIER', $e->errorCode === DatabaseError::IDENTIFIER);
}

try {
    $db->table('bookings')->insert([
        'reference' => 'BK-BAD',
        'guest' => 'Bad',
        'seats' => 1,
        'starts_at' => '2026-12-17 09:00:00',
        'note") VALUES ("x"); DROP TABLE bookings; --' => 'x',
    ]);
    $h->ok('a hostile insert column is refused', false);
} catch (DatabaseError $e) {
    $h->ok('a hostile insert column is E_SQL_IDENTIFIER', $e->errorCode === DatabaseError::IDENTIFIER);
}

$h->ok('all attempts left the table intact', $db->schema()->has('bookings'));

exit($h->report());
