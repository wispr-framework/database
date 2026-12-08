<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * A SELECT/INSERT/UPDATE/DELETE builder that binds every value.
 *
 * The object is a description of a query, not a cursor: get() can be called as
 * often as needed, and a later insert is visible to the same object. That is why
 * there is no statement cache here — caching one would make the builder's result
 * depend on when it was first read.
 */
final class Query
{
    /** @var list<string> */
    private array $columns = ['*'];

    /** @var list<array{column: string, values: list<string|int|float|bool|null>, in: bool}> */
    private array $wheres = [];

    /** @var list<array{column: string, direction: 'ASC'|'DESC'}> */
    private array $orders = [];

    private ?int $limit = null;

    private int $offset = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $table,
    ) {
    }

    public function select(string ...$columns): self
    {
        if ($columns === []) {
            $this->columns = ['*'];

            return $this;
        }

        if (in_array('*', $columns, true) && count($columns) !== 1) {
            throw new \InvalidArgumentException("'*' cannot be combined with named columns.");
        }

        foreach ($columns as $column) {
            if ($column !== '*') {
                $this->connection->quoteIdentifier($column);
            }
        }

        $this->columns = array_values($columns);

        return $this;
    }

    public function where(string $column, mixed $value): self
    {
        $this->connection->quoteIdentifier($column);
        $this->wheres[] = [
            'column' => $column,
            'values' => [$this->bindable($value)],
            'in' => false,
        ];

        return $this;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public function whereIn(string $column, array $values): self
    {
        $this->connection->quoteIdentifier($column);

        $normalized = [];

        foreach ($values as $value) {
            $normalized[] = $this->bindable($value);
        }

        $this->wheres[] = ['column' => $column, 'values' => $normalized, 'in' => true];

        return $this;
    }

    public function orderBy(string $column, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $this->connection->quoteIdentifier($column);
        $this->orders[] = [
            'column' => $column,
            'direction' => $direction === \SortDirection::Descending ? 'DESC' : 'ASC',
        ];

        return $this;
    }

    public function limit(int $limit, int $offset = 0): self
    {
        if ($limit < 0 || $offset < 0) {
            throw new \InvalidArgumentException('limit() and its offset must be zero or greater.');
        }

        $this->limit = $limit;
        $this->offset = $offset;

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get(): array
    {
        [$sql, $parameters] = $this->selectSql();
        $statement = $this->run($sql, $parameters);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        $query = clone $this;
        $query->limit = 1;

        return $query->get()[0] ?? null;
    }

    /**
     * The number of matching rows, before limit() and orderBy(): a count that
     * shrank because the page size was applied would be useless for pagination.
     */
    public function count(): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $this->connection->quoteIdentifier($this->table);
        $parameters = [];
        $where = $this->whereSql($parameters);

        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }

        return (int) $this->run($sql, $parameters)->fetchColumn();
    }

    /**
     * @return list<mixed>
     */
    public function pluck(string $column): array
    {
        $this->connection->quoteIdentifier($column);

        $query = clone $this;
        $query->columns = [$column];

        $values = [];

        foreach ($query->get() as $row) {
            $values[] = $row[$column] ?? null;
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return int the generated id, as an int even when the driver reports a string
     */
    public function insert(array $values): int
    {
        $columns = $this->columnsOf($values);

        if ($columns === []) {
            throw new \InvalidArgumentException('insert() needs at least one column.');
        }

        $sql = 'INSERT INTO ' . $this->connection->quoteIdentifier($this->table)
            . ' (' . implode(', ', array_map($this->connection->quoteIdentifier(...), $columns)) . ')'
            . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        $parameters = [];

        foreach ($columns as $column) {
            $parameters[] = $this->bindable($values[$column]);
        }

        $this->run($sql, $parameters);

        return (int) $this->connection->pdo()->lastInsertId();
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return int the number of rows the driver reports as inserted
     */
    public function insertMany(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $columns = $this->columnsOf($rows[0]);

        if ($columns === []) {
            throw new \InvalidArgumentException('insertMany() needs at least one column.');
        }

        $groups = [];
        $parameters = [];

        foreach ($rows as $row) {
            if (count($row) !== count($columns)) {
                throw new \InvalidArgumentException('Every row passed to insertMany() must have the same columns.');
            }

            $group = [];

            foreach ($columns as $column) {
                if (!array_key_exists($column, $row)) {
                    throw new \InvalidArgumentException(
                        sprintf('Every row passed to insertMany() must contain the "%s" column.', $column),
                    );
                }

                $group[] = '?';
                $parameters[] = $this->bindable($row[$column]);
            }

            $groups[] = '(' . implode(', ', $group) . ')';
        }

        $sql = 'INSERT INTO ' . $this->connection->quoteIdentifier($this->table)
            . ' (' . implode(', ', array_map($this->connection->quoteIdentifier(...), $columns)) . ')'
            . ' VALUES ' . implode(', ', $groups);

        return $this->run($sql, $parameters)->rowCount();
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return int the number of affected rows
     */
    public function update(array $values): int
    {
        $columns = $this->columnsOf($values);

        if ($columns === []) {
            throw new \InvalidArgumentException('update() needs at least one column.');
        }

        $assignments = implode(', ', array_map(
            fn (string $column): string => $this->connection->quoteIdentifier($column) . ' = ?',
            $columns,
        ));

        $parameters = [];

        foreach ($columns as $column) {
            $parameters[] = $this->bindable($values[$column]);
        }

        $sql = 'UPDATE ' . $this->connection->quoteIdentifier($this->table) . ' SET ' . $assignments;
        $where = $this->whereSql($parameters);

        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }

        return $this->run($sql, $parameters)->rowCount();
    }

    /**
     * @return int the number of affected rows
     */
    public function delete(): int
    {
        $sql = 'DELETE FROM ' . $this->connection->quoteIdentifier($this->table);
        $parameters = [];
        $where = $this->whereSql($parameters);

        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }

        return $this->run($sql, $parameters)->rowCount();
    }

    /**
     * @return array{0: string, 1: list<string|int|float|bool|null>}
     */
    private function selectSql(): array
    {
        $columns = $this->columns === ['*']
            ? '*'
            : implode(', ', array_map($this->connection->quoteIdentifier(...), $this->columns));

        $sql = 'SELECT ' . $columns . ' FROM ' . $this->connection->quoteIdentifier($this->table);
        $parameters = [];
        $where = $this->whereSql($parameters);

        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }

        if ($this->orders !== []) {
            $orders = array_map(
                fn (array $order): string => $this->connection->quoteIdentifier($order['column'])
                    . ' ' . $order['direction'],
                $this->orders,
            );

            $sql .= ' ORDER BY ' . implode(', ', $orders);
        }

        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;

            if ($this->offset > 0) {
                $sql .= ' OFFSET ' . $this->offset;
            }
        }

        return [$sql, $parameters];
    }

    /**
     * @param list<string|int|float|bool|null> $parameters appended in SQL order
     */
    private function whereSql(array &$parameters): string
    {
        $parts = [];

        foreach ($this->wheres as $where) {
            $column = $this->connection->quoteIdentifier($where['column']);

            if ($where['in']) {
                if ($where['values'] === []) {
                    // An empty IN list matches nothing; "IN ()" is a syntax error.
                    $parts[] = '0 = 1';

                    continue;
                }

                $parts[] = $column . ' IN (' . implode(', ', array_fill(0, count($where['values']), '?')) . ')';

                foreach ($where['values'] as $value) {
                    $parameters[] = $value;
                }

                continue;
            }

            $value = $where['values'][0] ?? null;

            if ($value === null) {
                // = NULL is never true, in every dialect.
                $parts[] = $column . ' IS NULL';

                continue;
            }

            $parts[] = $column . ' = ?';
            $parameters[] = $value;
        }

        return implode(' AND ', $parts);
    }

    /**
     * @param list<string|int|float|bool|null> $parameters
     */
    private function run(string $sql, array $parameters): \PDOStatement
    {
        $statement = $this->connection->pdo()->prepare($sql);

        if ($statement === false) {
            throw new \RuntimeException('The database refused to prepare the statement.');
        }

        foreach ($parameters as $index => $value) {
            $statement->bindValue(
                $index + 1,
                $value,
                match (true) {
                    $value === null => \PDO::PARAM_NULL,
                    is_bool($value) => \PDO::PARAM_BOOL,
                    is_int($value) => \PDO::PARAM_INT,
                    default => \PDO::PARAM_STR,
                },
            );
        }

        $statement->execute();

        return $statement;
    }

    /**
     * Turns a caller value into something PDO accepts without guessing.
     *
     * Booleans stay booleans so run() can bind them as PARAM_BOOL: PostgreSQL
     * refuses `boolean = 1`, and SQLite/MySQL store PARAM_BOOL as 1/0 anyway.
     */
    private function bindable(mixed $value): string|int|float|bool|null
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if ($value === null || is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }

        throw new \InvalidArgumentException(
            'A bound value must be a scalar, null, a DateTimeInterface or a Stringable; '
            . get_debug_type($value) . ' given.',
        );
    }

    /**
     * @param array<string|int, mixed> $values
     *
     * @return list<string>
     */
    private function columnsOf(array $values): array
    {
        $columns = [];

        foreach (array_keys($values) as $key) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('Column names must be strings: use an associative array.');
            }

            $this->connection->quoteIdentifier($key);
            $columns[] = $key;
        }

        return $columns;
    }
}
