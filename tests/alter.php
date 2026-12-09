<?php

declare(strict_types=1);

/**
 * ALTER, on every engine the package claims.
 *
 * The point is not that the SQL runs — it is that a column added later is typed
 * by the same code as a column created with the table, and that the two
 * destructive mistakes are refused before they reach a database: a NOT NULL
 * column with no default, and an alteration that changes nothing.
 *
 * With no DSN in the environment, the MySQL and PostgreSQL passes are skipped.
 *
 * Run:
 *   php packages/database/tests/alter.php
 *   WISPR_TEST_MYSQL_DSN=... WISPR_TEST_PGSQL_DSN=... php packages/database/tests/alter.php
 */

require __DIR__ . '/bootstrap.php';

use Wispr\Database\ColumnSql;
use Wispr\Database\Connection;
use Wispr\Database\Schema;

$failures = 0;
$check = static function (string $label, bool $ok) use (&$failures): void {
    echo $ok ? "  ok    {$label}\n" : "  FAIL  {$label}\n";
    $failures += $ok ? 0 : 1;
};

$refused = static function (callable $fn): bool {
    try {
        $fn();
    } catch (LogicException) {
        return true;
    }

    return false;
};

$drivers = [
    'sqlite' => static fn (): Connection => Connection::sqlite(':memory:'),
    'mysql' => static function (): ?Connection {
        $dsn = getenv('WISPR_TEST_MYSQL_DSN');

        return is_string($dsn) && $dsn !== ''
            ? Connection::open($dsn, getenv('WISPR_TEST_MYSQL_USER') ?: null, getenv('WISPR_TEST_MYSQL_PASSWORD') ?: null)
            : null;
    },
    'pgsql' => static function (): ?Connection {
        $dsn = getenv('WISPR_TEST_PGSQL_DSN');

        return is_string($dsn) && $dsn !== ''
            ? Connection::open($dsn, getenv('WISPR_TEST_PGSQL_USER') ?: null, getenv('WISPR_TEST_PGSQL_PASSWORD') ?: null)
            : null;
    },
];

foreach ($drivers as $driver => $connect) {
    echo "\n== {$driver} ==\n";

    $db = $connect();

    if ($db === null) {
        echo "  skipped: no DSN in the environment\n";

        continue;
    }

    $table = 'alter_probe_' . substr(md5($driver . microtime(true)), 0, 6);
    $schema = $db->schema();
    $schema->dropIfExists($table);

    $schema->create($table, static function (Wispr\Database\Table $t): void {
        $t->id();
        $t->string('username', 40);
    });

    $db->table($table)->insert(['username' => 'alice']);

    echo "a column can be added to a table that already has rows\n";

    $schema->alter($table, static function (Wispr\Database\AlterTable $t): void {
        $t->string('email', 190)->nullable();
        $t->unique('email');
    });

    $row = $db->table($table)->first();
    $check('the existing row survives', ($row['username'] ?? null) === 'alice');
    $check('and the new column is NULL, not a blank string', $row['email'] === null);

    $db->table($table)->where('id', 1)->update(['email' => 'alice@example.test']);
    $check('a value can be written to it', $db->table($table)->where('email', 'alice@example.test')->first() !== null);

    $duplicate = false;

    try {
        $db->table($table)->insert(['username' => 'bob', 'email' => 'alice@example.test']);
    } catch (Throwable) {
        $duplicate = true;
    }

    $check('the unique index is real', $duplicate);

    echo "\na default fills the rows that are already there\n";

    $schema->alter($table, static function (Wispr\Database\AlterTable $t): void {
        $t->integer('visits')->default(0);
    });

    $check('existing rows receive the default', (int) $db->table($table)->first()['visits'] === 0);

    echo "\nthe two mistakes are refused before touching the database\n";

    $check('a NOT NULL column with no default is refused', $refused(static fn () => $schema->alter($table, static function (Wispr\Database\AlterTable $t): void {
        $t->string('impossible', 10);
    })));

    $check('an alteration with no change is refused', $refused(static fn () => $schema->alter($table, static function (Wispr\Database\AlterTable $t): void {
    })));

    echo "\na column can be dropped\n";

    $schema->alter($table, static function (Wispr\Database\AlterTable $t): void {
        $t->drop('visits');
    });

    $row = $db->table($table)->first();
    $check('the column is gone', !array_key_exists('visits', $row));

    echo "\na later column is typed exactly like an early one\n";

    $rendered = [];
    $schema->alter($table, static function (Wispr\Database\AlterTable $t) use (&$rendered): void {
        $t->string('late', 42)->nullable();
        $rendered = $t->toSql();
    });

    $expected = ColumnSql::definition($db, [
        'name' => 'late', 'type' => 'string', 'length' => 42,
        'nullable' => true, 'hasDefault' => false, 'default' => null,
    ]);

    $check('ALTER renders the same definition CREATE would', str_contains($rendered[0], $expected));

    $schema->dropIfExists($table);
}

echo "\n" . ($failures === 0 ? "alter: all clear\n" : "alter: {$failures} failure(s)\n");

exit($failures === 0 ? 0 : 1);
