<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * A database failure the application can act on.
 *
 * The kernel's rule applies here too: every failure carries a stable code and a
 * sentence that says what to do. A PDOException says what Postgres disliked; it
 * does not tell the developer which of their own rules they broke.
 */
final class DatabaseError extends \RuntimeException
{
    public const IDENTIFIER = 'E_SQL_IDENTIFIER';
    public const DRIVER = 'E_SQL_DRIVER';
    public const MIGRATION_FAILED = 'E_MIGRATION_FAILED';
    public const NOTHING_TO_ROLLBACK = 'E_NOTHING_TO_ROLLBACK';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly string $fix,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function identifier(string $identifier): self
    {
        return new self(
            self::IDENTIFIER,
            sprintf('"%s" is not a usable SQL identifier.', $identifier),
            'Use ASCII letters, digits and underscores only, starting with a letter or an underscore. '
            . 'The builder quotes identifiers itself; never pass quoted or qualified names.',
        );
    }

    public static function driver(string $driver): self
    {
        return new self(
            self::DRIVER,
            sprintf('The "%s" database driver is not supported.', $driver),
            'Use sqlite, mysql or pgsql. The driver is the prefix of the DSN.',
        );
    }

    public static function migrationFailed(string $migration, \Throwable $previous): self
    {
        return new self(
            self::MIGRATION_FAILED,
            sprintf('Migration %s failed: %s', $migration, $previous->getMessage()),
            'Fix the migration and run the command again. The migration transaction was rolled back, '
            . 'so it does not appear in schema_migrations.',
            $previous,
        );
    }

    public static function nothingToRollback(): self
    {
        return new self(
            self::NOTHING_TO_ROLLBACK,
            'There is no applied migration left to roll back.',
            'Check the applied migrations with applied() before rolling back; only applied migrations can be reversed.',
        );
    }
}
