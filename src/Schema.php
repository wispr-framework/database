<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * Creates and inspects tables. There is no alter-table grammar in v1: a table
 * change is a migration that creates the new shape, not a builder with a hundred
 * driver-specific branches.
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
