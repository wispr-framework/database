<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * One PDO handle, with the handful of rules the package will not let a caller
 * change: exceptions on error, associative rows, and real prepares.
 *
 * The driver is read from the DSN once and only ever names a whitelisted
 * dialect; no caller string reaches a quote or an SQL keyword.
 */
final class Connection
{
    private const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** How deep transaction() is nested; only zero opens a real transaction. */
    private int $transactionLevel = 0;

    private function __construct(private readonly \PDO $pdo)
    {
    }

    public static function sqlite(string $path = ':memory:'): self
    {
        return self::open('sqlite:' . $path);
    }

    /**
     * The DSN may include its prefix or not; a caller who writes
     * mysql('host=...') and one who writes mysql('mysql:host=...') mean the
     * same thing.
     */
    public static function mysql(string $dsn, string $user, string $password): self
    {
        return self::open(self::prefix('mysql', $dsn), $user, $password);
    }

    public static function pgsql(string $dsn, string $user, string $password): self
    {
        return self::open(self::prefix('pgsql', $dsn), $user, $password);
    }

    /**
     * @param array<int, mixed> $options driver options that do not weaken the three flags below
     */
    public static function open(
        string $dsn,
        ?string $user = null,
        ?string $password = null,
        array $options = [],
    ): self {
        $separator = strpos($dsn, ':');
        $driver = $separator === false ? '' : strtolower(substr($dsn, 0, $separator));

        if (!in_array($driver, ['sqlite', 'mysql', 'pgsql'], true)) {
            throw DatabaseError::driver($driver === '' ? $dsn : $driver);
        }

        // Applied after the caller's options: a connection that can swallow an
        // error, or that interpolates values into the SQL, is not this package.
        $options[\PDO::ATTR_ERRMODE] = \PDO::ERRMODE_EXCEPTION;
        $options[\PDO::ATTR_DEFAULT_FETCH_MODE] = \PDO::FETCH_ASSOC;
        $options[\PDO::ATTR_EMULATE_PREPARES] = false;

        return new self(new \PDO($dsn, $user, $password, $options));
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    public function table(string $name): Query
    {
        $this->quoteIdentifier($name);

        return new Query($this, $name);
    }

    public function schema(): Schema
    {
        return new Schema($this);
    }

    /**
     * Runs the callback in a transaction and returns its result.
     *
     * A nested call does not open a second transaction: PDO has no nested
     * transactions, and pretending otherwise is how half-committed writes
     * happen. It uses a savepoint inside the open transaction instead, so a
     * nested failure can be undone without discarding the outer work.
     *
     * @param callable(self): mixed $fn
     */
    public function transaction(callable $fn): mixed
    {
        $level = $this->transactionLevel;
        $savepoint = 'wispr_sp_' . $level;

        if ($level === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }

        $this->transactionLevel++;

        try {
            $result = $fn($this);
        } catch (\Throwable $e) {
            $this->transactionLevel--;

            if ($level === 0) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } else {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            }

            throw $e;
        }

        $this->transactionLevel--;

        if ($level === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }

        return $result;
    }

    /**
     * Quotes a table or column name after checking it against a strict pattern.
     *
     * PDO::quote() quotes values, not identifiers, and using it for a name is a
     * common source of injection. Every identifier in this package passes
     * through this method, so there is one place to audit.
     */
    public function quoteIdentifier(string $identifier): string
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $identifier) !== 1) {
            throw DatabaseError::identifier($identifier);
        }

        $quote = $this->driver() === 'mysql' ? '`' : '"';

        return $quote . $identifier . $quote;
    }

    private static function prefix(string $driver, string $dsn): string
    {
        return str_starts_with($dsn, $driver . ':') ? $dsn : $driver . ':' . $dsn;
    }
}
