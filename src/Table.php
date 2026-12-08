<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * The column list Schema::create() hands to a closure.
 *
 * Definitions are collected first and rendered once, because nullable() and
 * default() describe the column just declared. Rendering at declaration time
 * would make modifier order significant, which is a trap.
 */
final class Table
{
    /** @var list<array{name: string, type: string, length: int, nullable: bool, hasDefault: bool, default: string|int|float|bool|null}> */
    private array $columns = [];

    /** @var list<array{columns: list<string>, unique: bool}> */
    private array $indexes = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly string $name,
    ) {
        $connection->quoteIdentifier($name);
    }

    public function id(): self
    {
        return $this->add('id', 'id');
    }

    public function string(string $name, int $length = 255): self
    {
        if ($length < 1) {
            throw new \InvalidArgumentException('A VARCHAR length must be at least 1.');
        }

        return $this->add($name, 'string', $length);
    }

    /**
     * A UUID in its canonical 36-character form.
     *
     * A binary(16) column would be smaller, but every query, log line and
     * support request would then need a conversion to be readable. The 20 bytes
     * are worth it.
     */
    public function uuid(string $name): self
    {
        return $this->add($name, 'uuid', 36);
    }

    /** A ULID: 26 Crockford base32 characters, sortable by creation time. */
    public function ulid(string $name): self
    {
        return $this->add($name, 'ulid', 26);
    }

    public function text(string $name): self
    {
        return $this->add($name, 'text');
    }

    public function integer(string $name): self
    {
        return $this->add($name, 'integer');
    }

    public function boolean(string $name): self
    {
        return $this->add($name, 'boolean');
    }

    public function timestamp(string $name): self
    {
        return $this->add($name, 'timestamp');
    }

    public function timestamps(): self
    {
        $this->timestamp('created_at')->nullable();
        $this->timestamp('updated_at')->nullable();

        return $this;
    }

    public function nullable(): self
    {
        $index = $this->lastIndex();
        $column = $this->columns[$index];
        $column['nullable'] = true;
        $this->columns[$index] = $column;

        return $this;
    }

    public function default(mixed $value): self
    {
        $index = $this->lastIndex();
        $column = $this->columns[$index];
        $column['default'] = $this->literal($value);
        $column['hasDefault'] = true;
        $this->columns[$index] = $column;

        return $this;
    }

    public function unique(string ...$columns): self
    {
        return $this->addIndex(array_values($columns), true);
    }

    public function index(string ...$columns): self
    {
        return $this->addIndex(array_values($columns), false);
    }

    /**
     * Used by Schema::create(); not part of the closure-facing API.
     *
     * @return list<string>
     */
    public function toSql(): array
    {
        if ($this->columns === []) {
            throw new \LogicException('A table needs at least one column.');
        }

        $definitions = array_map(
            fn (array $column): string => $this->connection->quoteIdentifier($column['name'])
                . ' ' . $this->columnSql($column),
            $this->columns,
        );

        $statements = [
            'CREATE TABLE ' . $this->connection->quoteIdentifier($this->name)
            . ' (' . implode(', ', $definitions) . ')',
        ];

        foreach ($this->indexes as $index) {
            $statements[] = 'CREATE ' . ($index['unique'] ? 'UNIQUE ' : '') . 'INDEX '
                . $this->connection->quoteIdentifier($this->indexName($index['columns'], $index['unique']))
                . ' ON ' . $this->connection->quoteIdentifier($this->name)
                . ' (' . implode(', ', array_map($this->connection->quoteIdentifier(...), $index['columns'])) . ')';
        }

        return $statements;
    }

    private function add(string $name, string $type, int $length = 0): self
    {
        $this->connection->quoteIdentifier($name);
        $this->columns[] = [
            'name' => $name,
            'type' => $type,
            'length' => $length,
            'nullable' => false,
            'hasDefault' => false,
            'default' => null,
        ];

        return $this;
    }

    /**
     * @param list<string> $columns
     */
    private function addIndex(array $columns, bool $unique): self
    {
        if ($columns === []) {
            throw new \InvalidArgumentException('An index needs at least one column.');
        }

        foreach ($columns as $column) {
            $this->connection->quoteIdentifier($column);
        }

        $this->indexes[] = ['columns' => $columns, 'unique' => $unique];

        return $this;
    }

    /**
     * @param array{name: string, type: string, length: int, nullable: bool, hasDefault: bool, default: string|int|float|bool|null} $column
     */
    private function columnSql(array $column): string
    {
        $driver = $this->connection->driver();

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
            $sql .= ' DEFAULT ' . $this->defaultSql($column['default'], $driver);
        }

        return $sql;
    }

    private function defaultSql(string|int|float|bool|null $value, string $driver): string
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

        $quoted = $this->connection->pdo()->quote($value);

        if ($quoted === false) {
            throw new \RuntimeException('The database driver cannot quote this default value.');
        }

        return $quoted;
    }

    private function lastIndex(): int
    {
        $index = count($this->columns) - 1;

        if ($index < 0) {
            throw new \LogicException('nullable() and default() must follow a column declaration.');
        }

        return $index;
    }

    private function literal(mixed $value): string|int|float|bool|null
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if (is_bool($value) || is_string($value) || is_int($value) || is_float($value) || $value === null) {
            return $value;
        }

        throw new \InvalidArgumentException(
            'A column default must be a scalar, null, a DateTimeInterface or a Stringable; '
            . get_debug_type($value) . ' given.',
        );
    }

    /**
     * MySQL caps identifiers at 64 characters; a deterministic hash keeps a long
     * table and column list from producing an ambiguous truncated name.
     *
     * @param list<string> $columns
     */
    private function indexName(array $columns, bool $unique): string
    {
        $suffix = $unique ? '_unique' : '_index';
        $name = $this->name . '_' . implode('_', $columns) . $suffix;

        if (strlen($name) <= 60) {
            return $name;
        }

        return substr($this->name, 0, 32) . '_' . substr(hash('sha256', $name), 0, 16) . $suffix;
    }
}
