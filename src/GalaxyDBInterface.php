<?php
declare(strict_types=1);
namespace Galaxy\DB;

interface GalaxyDBInterface
{

    public function getSourceDescription(): SourceDescription;
    /** @return list<SchemaReference> */
    public function listSchemas(): array;
    /** @return list<TableReference> */
    public function listTables(?string $schema = null): array;
    public function hasTable(string $table, ?string $schema = null): bool;
    public function getTableSchema(string $table, ?string $schema = null): TableSchema;
    /** Errors may occur during iteration. @return iterable<array<string,mixed>> */
    public function selectRows(array $query): iterable;
    public function selectRow(array $query): ?array;
    public function findRowByPrimaryKey(array $query): ?array;
    public function hasMatchingRows(array $query): bool;
    public function countRows(array $query): int;
    public function insertRow(array $query): WriteResult;
    public function updateRows(array $query): WriteResult;
    public function upsertRow(array $query): WriteResult;
    public function deleteRows(array $query): WriteResult;
    public function deleteRowByPrimaryKey(array $query): WriteResult;

}
