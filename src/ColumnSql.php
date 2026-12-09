<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * The one place a column becomes SQL.
 *
 * CREATE and ALTER both call it, so an added column can never be typed
 * differently from the same column created with the table — the divergence that
 * quietly breaks a fresh install while the migrated one keeps working.
 */
final class ColumnSql
{
    /**
     * @param array{name: string, type: string, length: int, nullable: bool, hasDefault: bool, default: string|int|float|bool|null} $column
     */
    public static function definition(Connection $connection, array $column): string
    {
        $driver = $connection->driver();

        if ($column['type'] === 'id') {
            return match ($driver) {
                'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'pgsql' => 'BIGSERIAL PRIMARY KEY',
                default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            };
        }

        $type = match ($column['type']) {
            'string' => 'VARCHAR(' . $column['length'] . ')',
            'text' => 'TEXT',
            'integer' => 'INTEGER',
            'boolean' => match ($driver) {
                'mysql' => 'TINYINT(1)',
                'pgsql' => 'BOOLEAN',
                default => 'INTEGER',
            },
            'uuid' => match ($driver) {
                'pgsql' => 'UUID',
                default => 'CHAR(36)',
            },
            'ulid' => 'CHAR(26)',
            'timestamp' => match ($driver) {
                'mysql' => 'DATETIME',
                'pgsql' => 'TIMESTAMP',
                default => 'TEXT',
            },
            default => throw new \LogicException('Unreachable column type: ' . $column['type']),
        };

        $sql = $type . ($column['nullable'] ? ' NULL' : ' NOT NULL');

        if ($column['hasDefault']) {
            $sql .= ' DEFAULT ' . self::defaultLiteral($connection, $column['default'], $driver);
        }

        return $sql;
    }

    public static function defaultLiteral(Connection $connection, string|int|float|bool|null $value, string $driver): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            // PostgreSQL refuses an integer default on a boolean column.
            return $driver === 'pgsql' ? ($value ? 'TRUE' : 'FALSE') : ($value ? '1' : '0');
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $quoted = $connection->pdo()->quote($value);

        if ($quoted === false) {
            throw new \RuntimeException('The database driver cannot quote this default value.');
        }

        return $quoted;
    }

    /**
     * A deterministic index name: the same columns always produce the same name,
     * so ALTER can create an index a CREATE would have created, and neither
     * collides with an existing one.
     *
     * @param list<string> $columns
     */
    public static function indexName(string $table, array $columns, bool $unique): string
    {
        $suffix = $unique ? '_unique' : '_index';
        $name = $table . '_' . implode('_', $columns) . $suffix;

        if (strlen($name) <= 60) {
            return $name;
        }

        return substr($table, 0, 32) . '_' . substr(hash('sha256', $name), 0, 16) . $suffix;
    }
}
