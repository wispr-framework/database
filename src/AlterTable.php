<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * `ALTER TABLE`, in the same fluent shape as Table.
 *
 *     $db->schema()->alter('users', function (AlterTable $t): void {
 *         $t->string('email', 190)->nullable();
 *         $t->unique('email');
 *         $t->drop('legacy_column');
 *     });
 *
 * Two portable limits are stated rather than hidden:
 *
 *   - a NOT NULL column added without a default is refused, because SQLite
 *     cannot do it and MySQL would invent '' for existing rows;
 *   - dropping a column is supported by every engine here, but an engine may
 *     refuse to drop one that an index uses — the database says so, loudly.
 */
final class AlterTable
{
    /** @var list<array{name: string, type: string, length: int, nullable: bool, hasDefault: bool, default: string|int|float|bool|null}> */
    private array $added = [];

    /** @var list<string> */
    private array $dropped = [];

    /** @var list<array{columns: list<string>, unique: bool}> */
    private array $indexes = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly string $table,
    ) {
        $connection->quoteIdentifier($table);
    }

    public function string(string $name, int $length = 255): self
    {
        if ($length < 1) {
            throw new \InvalidArgumentException('A VARCHAR length must be at least 1.');
        }

        return $this->add($name, 'string', $length);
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

    public function uuid(string $name): self
    {
        return $this->add($name, 'uuid', 36);
    }

    public function ulid(string $name): self
    {
        return $this->add($name, 'ulid', 26);
    }

    public function nullable(): self
    {
        $this->last()['nullable'] = true;

        return $this;
    }

    public function default(string|int|float|bool|null $value): self
    {
        $this->last()['hasDefault'] = true;
        $this->last()['default'] = $value;

        return $this;
    }

    public function drop(string ...$columns): self
    {
        foreach ($columns as $column) {
            $this->connection->quoteIdentifier($column);
            $this->dropped[] = $column;
        }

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

    /** @return list<string> */
    public function toSql(): array
    {
        if ($this->added === [] && $this->dropped === [] && $this->indexes === []) {
            throw new \LogicException('An alteration needs at least one change.');
        }

        $table = $this->connection->quoteIdentifier($this->table);
        $statements = [];

        foreach ($this->added as $column) {
            if (!$column['nullable'] && !$column['hasDefault']) {
                throw new \LogicException(
                    'Adding a NOT NULL column needs a default: existing rows have no value for it. '
                    . 'Make ' . $column['name'] . ' nullable, or give it a default.',
                );
            }

            $statements[] = 'ALTER TABLE ' . $table
                . ' ADD COLUMN ' . $this->connection->quoteIdentifier($column['name'])
                . ' ' . ColumnSql::definition($this->connection, $column);
        }

        foreach ($this->dropped as $column) {
            $statements[] = 'ALTER TABLE ' . $table
                . ' DROP COLUMN ' . $this->connection->quoteIdentifier($column);
        }

        foreach ($this->indexes as $index) {
            $statements[] = 'CREATE ' . ($index['unique'] ? 'UNIQUE ' : '') . 'INDEX '
                . $this->connection->quoteIdentifier(ColumnSql::indexName($this->table, $index['columns'], $index['unique']))
                . ' ON ' . $table
                . ' (' . implode(', ', array_map($this->connection->quoteIdentifier(...), $index['columns'])) . ')';
        }

        return $statements;
    }

    private function add(string $name, string $type, int $length = 0): self
    {
        $this->connection->quoteIdentifier($name);
        $this->added[] = [
            'name' => $name,
            'type' => $type,
            'length' => $length,
            'nullable' => false,
            'hasDefault' => false,
            'default' => null,
        ];

        return $this;
    }

    /** @param list<string> $columns */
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
     * @return array{name: string, type: string, length: int, nullable: bool, hasDefault: bool, default: string|int|float|bool|null}
     */
    private function &last(): array
    {
        $index = count($this->added) - 1;

        if ($index < 0) {
            throw new \LogicException('nullable() and default() must follow a column declaration.');
        }

        return $this->added[$index];
    }
}
