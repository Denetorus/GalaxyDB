# ADR-002 — SQLite adapter and shared PDO implementation

[Русская версия](ADR-002-SqliteAdapter.ru.md)

Status — accepted.
Date — 2026-12-08.

## Decision

`SqliteAdapter` takes an existing PDO SQLite connection and application-provided table definitions for the `main` database. SQLite 3.35 or later is required for `RETURNING`. The adapter enables foreign-key enforcement and rejects the connection if enforcement cannot be enabled. An enclosing transaction belongs to the caller. Each write uses one statement, and upsert uses the declared primary key.

The SQLite and PostgreSQL adapters share an internal `PdoAdapter` for validated queries, parameter binding, and row conversion. Each driver defines metadata lookup, SQL dialect details, binary binding, and error mapping. The structured query API and PostgreSQL public entry points are preserved. The JSON adapter can still run without PDO.

The application owns the physical schema. SQLite date/time values are represented as text, and exact decimal storage depends on the physical column affinity. String ordering uses BINARY collation. The adapter exposes no DDL, joins, arbitrary SQL, or transaction API.

## Dependencies

GalaxyDB requires PHP 8.4 or newer. PostgreSQL uses only pdo_pgsql and SQLite uses only pdo_sqlite. Both extensions are optional package suggestions. Schema migration is outside the runtime dependency tree.
