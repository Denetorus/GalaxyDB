# ADR‑001. Structured access to tabular data

Status: Accepted

[Русская версия](ADR-001-GalaxyDB.ru.md)

## Context

Applications need a common way to select and change rows in sources with different storage mechanisms. They need predictable query semantics and a way to discover differences in adapter capabilities.

## Decision

- An adapter implements `GalaxyDBInterface`. Each row operation accepts a structured array with the table name and operation-specific parameters. Schema definitions are supplied explicitly through `TableSchema`, `ColumnSchema` and key definitions. The API covers data access. Schema changes, arbitrary SQL and joins are outside its scope.
- The common query engine validates fields, column names and values by type. Filters follow three-valued logic and select only true matches. A selection applies the filter, sort, offset and limit, then projects columns. An explicit order with a unique final sort key is needed for stable pagination.
- `SchemaReference` and `TableReference` identify objects listed by the adapter. `TableSchema` describes columns and keys. `SourceDescription` reports the availability and limitations of each operation.
- Write queries that update or delete multiple rows require a filter. The caller can explicitly select all rows with `['all' => true]` as the filter. Key-based operations take all primary-key values. `WriteResult` exposes the affected row count and a complete key when known.
- The JSON adapter maps each configured table to an existing file. It validates the new dataset and encodes JSON before writing while holding a cooperative exclusive lock. This keeps validation errors from changing the file. I/O failures can leave an incomplete file. Atomic upsert and transactions are outside this adapter's contract.
- The PostgreSQL adapter receives an existing PDO connection and definitions for the tables it may access. Values go through prepared statement parameters. Identifiers are validated against the supplied metadata and quoted. Each mutation uses one statement, including primary-key upsert. Any enclosing transaction belongs to the caller.

## Consequences

Consumers can share query code across adapters and check optional capabilities through `getSourceDescription()`. Each consumer supplies accurate table definitions and chooses an adapter whose guarantees fit its storage and concurrency needs. Exact decimals are represented as strings to preserve precision. Unsupported operations and invalid requests are reported with exceptions.
