<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * Creates, alters and inspects tables.
 *
 * The alteration grammar is deliberately three operations — add a column, drop a
 * column, add an index — because those are the three that mean the same thing on
 * SQLite, MySQL and PostgreSQL. Renames, type changes and constraint juggling are
 * driver-specific, and pretending otherwise is how a migration works on one
 * engine and fails on the next.
 */
final class Schema
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param callable(Table): void $definition declares columns on the given Table
     */
    public function create(string $table, callable $definition): void
    {
        $definitionTable = new Table($this->connection, $table);
        $definition($definitionTable);

        foreach ($definitionTable->toSql() as $sql) {
            $this->connection->pdo()->exec($sql);
        }
    }

    /**
     * @param callable(AlterTable): void $definition declares the changes
     */
    public function alter(string $table, callable $definition): void
    {
        $alterTable = new AlterTable($this->connection, $table);
        $definition($alterTable);

        foreach ($alterTable->toSql() as $sql) {
            $this->connection->pdo()->exec($sql);
        }
    }

    public function dropIfExists(string $table): void
    {
        $this->connection->pdo()->exec(
            'DROP TABLE IF EXISTS ' . $this->connection->quoteIdentifier($table),
        );
    }

    public function has(string $table): bool
    {
        $this->connection->quoteIdentifier($table);

        $sql = match ($this->connection->driver()) {
            'mysql' => 'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = ?',
            'pgsql' => 'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = current_schema() AND table_name = ?',
            default => "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?",
        };

        $statement = $this->connection->pdo()->prepare($sql);

        if ($statement === false) {
            throw new \RuntimeException('The database refused to prepare the schema lookup.');
        }

        $statement->execute([$table]);

        return (int) $statement->fetchColumn() > 0;
    }
}
