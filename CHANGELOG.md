# Changelog

## 0.1.0-alpha — 2026-12-08

First published pre-release. No backwards-compatibility promise yet.

- **Connection** — PDO wrapper with a driver whitelist (`sqlite`, `mysql`,
  `pgsql`), exceptions, associative rows and real prepares, whatever options the
  caller passes. Nested transactions use savepoints, so a caught inner failure
  cannot commit the outer work.
- **Query** — bound values only: `where`, `whereIn`, `orderBy(SortDirection)`,
  `limit`, `insert`, `insertMany`, `update`, `delete`, `count`, `pluck`. There is
  no raw-SQL method, by design.
- **Schema and migrations** — a table builder with `id`, `string`, `text`,
  `integer`, `boolean`, `timestamp`, `uuid`, `ulid`, `unique` and `index`; a
  migrator with a ledger table and `up`/`down` closures.
- **Identifiers** — `Uuid::v4()`, `Uuid::v7()` and `Ulid::generate()`. v7 is the
  default advice: its timestamp prefix keeps a primary-key index in insertion
  order.
- 96 checks in the package, plus a driver battery that runs the same claims
  against SQLite, MySQL and PostgreSQL.

Known gaps: no joins, `GROUP BY`, `HAVING` or subqueries; no alter-table builder;
no schema introspection beyond `has()`.
