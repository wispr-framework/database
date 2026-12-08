<?php

declare(strict_types=1);

namespace Wispr\Database;

/**
 * Applies and reverses numbered migration files.
 *
 * A migration is a PHP file that returns two closures; it is not a class with a
 * naming convention, because a class name is one more thing that can disagree
 * with the filename. Order is the filename, always.
 */
final class Migrator
{
    private const TABLE = 'schema_migrations';

    public function __construct(
        private readonly Connection $db,
        private readonly string $directory,
    ) {
        if (!is_dir($directory)) {
            throw new \InvalidArgumentException('Migration directory does not exist: ' . $directory);
        }
    }

    /**
     * Applies every pending migration, oldest filename first.
     *
     * @return list<string> the migrations applied by this call
     */
    public function migrate(): array
    {
        $this->ensureTable();

        $applied = array_flip($this->applied());
        $ran = [];

        foreach ($this->files() as $file) {
            $name = basename($file, '.php');

            if (isset($applied[$name])) {
                continue;
            }

            $migration = $this->load($file);

            try {
                $this->db->transaction(function (Connection $db) use ($migration, $name): void {
                    $migration['up']($db);

                    $db->table(self::TABLE)->insert([
                        'migration' => $name,
                        'applied_at' => date('Y-m-d H:i:s'),
                    ]);
                });
            } catch (\Throwable $e) {
                throw $this->failed($name, $e);
            }

            $ran[] = $name;
        }

        return $ran;
    }

    /**
     * Reverses the newest applied migrations.
     *
     * @return list<string> the migrations rolled back, newest first
     */
    public function rollback(int $steps = 1): array
    {
        if ($steps < 1) {
            throw new \InvalidArgumentException('A rollback needs at least one step.');
        }

        $this->ensureTable();

        $targets = array_slice(array_reverse($this->applied()), 0, $steps);

        if ($targets === []) {
            throw DatabaseError::nothingToRollback();
        }

        $rolledBack = [];

        foreach ($targets as $name) {
            $file = $this->directory . '/' . $name . '.php';

            if (!is_file($file)) {
                throw DatabaseError::migrationFailed(
                    $name,
                    new \RuntimeException('The migration file is missing, so it cannot be rolled back.'),
                );
            }

            $migration = $this->load($file);

            try {
                $this->db->transaction(function (Connection $db) use ($migration, $name): void {
                    $migration['down']($db);
                    $db->table(self::TABLE)->where('migration', $name)->delete();
                });
            } catch (\Throwable $e) {
                throw $this->failed($name, $e);
            }

            $rolledBack[] = $name;
        }

        return $rolledBack;
    }

    /**
     * @return list<string> migration names that have no row in schema_migrations
     */
    public function pending(): array
    {
        $this->ensureTable();

        $applied = array_flip($this->applied());
        $pending = [];

        foreach ($this->files() as $file) {
            $name = basename($file, '.php');

            if (!isset($applied[$name])) {
                $pending[] = $name;
            }
        }

        return $pending;
    }

    /**
     * @return list<string> applied migration names, oldest first
     */
    public function applied(): array
    {
        $this->ensureTable();

        $names = $this->db->table(self::TABLE)
            ->select('migration')
            ->orderBy('applied_at', \SortDirection::Ascending)
            ->orderBy('migration', \SortDirection::Ascending)
            ->pluck('migration');

        return array_map(static fn (mixed $name): string => (string) $name, $names);
    }

    /**
     * @return list<string> absolute paths, sorted by filename
     */
    private function files(): array
    {
        $files = glob($this->directory . '/*.php');

        if ($files === false) {
            return [];
        }

        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @return array{up: callable(Connection): void, down: callable(Connection): void}
     */
    private function load(string $file): array
    {
        $migration = require $file;
        $message = 'The file must return an array with callable "up" and "down" keys.';

        if (!is_array($migration)) {
            throw DatabaseError::migrationFailed(basename($file), new \RuntimeException($message));
        }

        $up = $migration['up'] ?? null;
        $down = $migration['down'] ?? null;

        if (!is_callable($up) || !is_callable($down)) {
            throw DatabaseError::migrationFailed(basename($file), new \RuntimeException($message));
        }

        /** @var callable(Connection): void $up */
        /** @var callable(Connection): void $down */

        return ['up' => $up, 'down' => $down];
    }

    private function failed(string $name, \Throwable $e): DatabaseError
    {
        if ($e instanceof DatabaseError && $e->errorCode === DatabaseError::MIGRATION_FAILED) {
            return $e;
        }

        return DatabaseError::migrationFailed($name, $e);
    }

    /**
     * The ledger must exist before pending() or applied() can answer anything.
     * VARCHAR and TIMESTAMP are the intersection of the three dialects.
     */
    private function ensureTable(): void
    {
        $this->db->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE
            . ' (migration VARCHAR(255) PRIMARY KEY, applied_at TIMESTAMP NOT NULL)',
        );
    }
}
