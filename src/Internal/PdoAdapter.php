<?php
declare(strict_types=1);

namespace Galaxy\DB\Internal;

use Galaxy\DB\ColumnSchema;
use Galaxy\DB\DataType;
use Galaxy\DB\Exception\InvalidDataException;
use Galaxy\DB\Exception\InvalidQueryException;
use Galaxy\DB\Exception\TableNotFoundException;
use Galaxy\DB\GalaxyDBInterface;
use Galaxy\DB\OperationSupport;
use Galaxy\DB\SchemaReference;
use Galaxy\DB\SourceDescription;
use Galaxy\DB\TableReference;
use Galaxy\DB\TableSchema;
use Galaxy\DB\WriteResult;
use InvalidArgumentException;
use JsonException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/** @internal SQL access is restricted to explicitly configured table schemas. Does not create or migrate tables. */
abstract class PdoAdapter implements GalaxyDBInterface
{

    /** @var array<string, TableSchema> */
    private array $tables = [];

    abstract protected function tableExists(string $table, string $schema): bool;

    abstract protected function formatPaginationSql(?int $limit, int $offset): string;

    abstract protected function formatColumnExpression(ColumnSchema $column): string;

    abstract protected function mapDatabaseException(PDOException $error): Throwable;

    abstract protected function formatBinaryParameter(string $value): array;

    /** @param list<TableSchema> $tables */
    protected function __construct(
        protected readonly PDO $connection,
        array $tables,
        protected readonly string $defaultSchema,
    )
    {

        if (!array_is_list($tables)) {
            throw new InvalidArgumentException('Expected a schema list.');
        }
        self::quote($defaultSchema);
        foreach ($tables as $table) {

            if (!$table instanceof TableSchema) {
                throw new InvalidArgumentException('Expected TableSchema.');
            }
            self::quote($table->table);
            self::quote($table->schema ?? $defaultSchema);
            foreach ($table->columns as $column) {
                self::quote($column->name);
            }
            $id = $this->id($table->table, $table->schema);
            if (isset($this->tables[$id])) {
                throw new InvalidArgumentException('Duplicate table definition.');
            }
            $this->tables[$id] = $table;

        }

        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    }

    protected function describeSource(string $name, array $restrictions): SourceDescription
    {

        $operations = [];
        foreach ([
                'getSourceDescription',
                'listSchemas',
                'listTables',
                'hasTable',
                'getTableSchema',
                'selectRows',
                'selectRow',
                'findRowByPrimaryKey',
                'hasMatchingRows',
                'countRows',
                'insertRow',
                'updateRows',
                'upsertRow',
                'deleteRows',
                'deleteRowByPrimaryKey'
            ] as $operation) {
            $operations[$operation] = new OperationSupport(true);
        }
        return new SourceDescription($name, 'Prepared SQL for explicitly configured tables.',
            $this->defaultSchema, $operations, $restrictions);

    }

    public function listSchemas(): array
    {
        $names = [];
        foreach ($this->tables as $table) {
            $names[$table->schema ?? $this->defaultSchema] = true;
        }
        return array_map(static fn (string $name): SchemaReference => new SchemaReference($name), array_keys($names));
    }

    public function listTables(?string $schema = null): array
    {

        $result = [];
        foreach ($this->tables as $table) {
            $name = $table->schema ?? $this->defaultSchema;
            if ($name === ($schema ?? $this->defaultSchema) && $this->hasTable($table->table, $name)) {
                $result[] = new TableReference($table->table, $name);
            }
        }
        return $result;

    }

    public function hasTable(string $table, ?string $schema = null): bool
    {

        $id = $this->id($table, $schema);
        if (!isset($this->tables[$id])) {
            return false;
        }
        return $this->tableExists($table, $schema ?? $this->defaultSchema);

    }

    public function getTableSchema(string $table, ?string $schema = null): TableSchema
    {
        if (!$this->hasTable($table, $schema)) {
            throw new TableNotFoundException('Configured table does not exist.');
        }
        return $this->tables[$this->id($table, $schema)];
    }

    public function selectRows(array $query): iterable
    {

        [$table, $engine, $query] = $this->prepare('select', $query);
        $names = $query['columns'] ?? array_map(static fn (ColumnSchema $column): string => $column->name, $table->columns);
        $parameters = [];
        $sql = 'SELECT ' . implode(', ', array_map(self::quote(...), $names)) . ' FROM ' . $this->tableSql($table);
        $sql .= ' WHERE ' . $this->filter($query['filter'], $table, $parameters);
        if ($query['orderBy'] !== []) {

            $order = [];
            foreach ($query['orderBy'] as $sort) {
                $order[] = $this->formatColumnExpression($table->getColumnSchema($sort[0])) . ' ' . strtoupper($sort[1])
                . ' NULLS ' . strtoupper($sort[2] ?? 'last');
            }
            $sql .= ' ORDER BY ' . implode(', ', $order);

        }
        $sql .= $this->formatPaginationSql($query['limit'], $query['offset']);
        $statement = $this->execute($sql, $parameters);
        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $this->decodeRow($table, $row);
        }
        return $rows;

    }

    public function selectRow(array $query): ?array
    {
        [$table, $engine, $query] = $this->prepare('selectOne', $query);
        $query['limit'] = ($query['limit'] ?? null) === 0 ? 0 : 1;
        return $this->selectRows($query)[0] ?? null;
    }

    public function findRowByPrimaryKey(array $query): ?array
    {
        [$table, $engine, $query] = $this->prepare('findByKey', $query);
        return $this->selectRow(['table' => $table->table, 'schema' => $table->schema ?? $this->defaultSchema,
                'filter' => $engine->buildPrimaryKeyFilter($query['key'])]);
    }

    public function hasMatchingRows(array $query): bool
    {
        [$table, $engine, $query] = $this->prepare('exists', $query);
        $parameters = [];
        $where = $this->filter($query['filter'] ?? null, $table, $parameters);
        return (bool) $this->execute('SELECT EXISTS (SELECT 1 FROM ' . $this->tableSql($table)
            . ' WHERE ' . $where . ')', $parameters)->fetchColumn();
    }

    public function countRows(array $query): int
    {
        [$table, $engine, $query] = $this->prepare('count', $query);
        $parameters = [];
        $where = $this->filter($query['filter'] ?? null, $table, $parameters);
        return $this->integer($this->execute('SELECT COUNT(*) FROM ' . $this->tableSql($table)
                . ' WHERE ' . $where, $parameters)->fetchColumn());
    }

    public function insertRow(array $query): WriteResult
    {
        return $this->write('insert', $query);
    }

    public function updateRows(array $query): WriteResult
    {
        return $this->write('update', $query);
    }

    public function upsertRow(array $query): WriteResult
    {
        return $this->write('upsert', $query);
    }

    public function deleteRows(array $query): WriteResult
    {
        return $this->write('delete', $query);
    }

    public function deleteRowByPrimaryKey(array $query): WriteResult
    {
        return $this->write('deleteByKey', $query);
    }

    private function write(string $operation, array $query): WriteResult
    {

        [$table, $engine, $query] = $this->prepare($operation, $query);
        $parameters = [];
        $target = $this->tableSql($table);
        $values = $query['values'] ?? [];
        if ($operation === 'upsert') {

            foreach ($query['key'] as $name => $value) {
                if (array_key_exists($name, $values) && $values[$name] !== $value) {
                    throw new InvalidDataException('Upsert key and values disagree.');
                }
            }
            $values = array_replace($query['key'], $values);

        }
        foreach ($values as $name => $value) {
            if ($table->getColumnSchema($name)->generated) {
                throw new InvalidDataException('Generated columns cannot be written explicitly.');
            }
        }

        if (in_array($operation, ['insert', 'upsert'], true)) {

            foreach ($table->columns as $column) {
                if (!$column->generated && !$column->hasDefault && !$column->nullable
                    && !array_key_exists($column->name, $values)) {
                    throw new InvalidDataException('Required field is missing: ' . $column->name);
                }
            }
            $names = array_keys($values);
            $sql = 'INSERT INTO ' . $target;
            if ($names === []) {
                $sql .= ' DEFAULT VALUES';
            } else {
                $sql .= ' (' . implode(', ', array_map(self::quote(...), $names)) . ') VALUES ('
                . implode(', ', array_fill(0, count($names), '?')) . ')';
                foreach ($values as $name => $value) {
                    $parameters[] = $this->encode($table->getColumnSchema($name), $value);
                }
            }
            if ($operation === 'upsert') {

                $sql .= ' ON CONFLICT (' . implode(', ', array_map(self::quote(...), $table->primaryKey)) . ') DO UPDATE SET ';
                $updates = array_diff($names, $table->primaryKey);
                if ($updates === []) {
                    $updates = [$table->primaryKey[0]];
                }
                $sql .= implode(', ', array_map(static fn (string $name): string => self::quote($name)
                        . ' = EXCLUDED.' . self::quote($name), $updates));

            }

        } else {

            $sql = $operation === 'update' ? 'UPDATE ' . $target . ' SET ' : 'DELETE FROM ' . $target;
            if ($operation === 'update') {

                $assignments = [];
                foreach ($values as $name => $value) {
                    $assignments[] = self::quote($name) . ' = ?';
                    $parameters[] = $this->encode($table->getColumnSchema($name), $value);
                }
                $sql .= implode(', ', $assignments);

            }
            $filter = $operation === 'deleteByKey' ? $engine->buildPrimaryKeyFilter($query['key']) : $query['filter'];
            $sql .= ' WHERE ' . $this->filter($filter, $table, $parameters);

        }

        $returning = $table->primaryKey === [] ? '1' : implode(', ', array_map(self::quote(...), $table->primaryKey));
        $statement = $this->execute($sql . ' RETURNING ' . $returning, $parameters);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $key = count($rows) === 1 && $table->primaryKey !== [] ? $this->decodeRow($table, $rows[0]) : null;
        return new WriteResult(count($rows), $key);

    }

    private function prepare(string $operation, array $query): array
    {

        if (!isset($query['table']) || !is_string($query['table'])
            || (array_key_exists('schema', $query) && $query['schema'] !== null && !is_string($query['schema']))) {
            throw new InvalidQueryException('A table name and optional schema string are required.');
        }
        $table = $this->getTableSchema($query['table'], $query['schema'] ?? null);
        $columns = array_map(static fn (ColumnSchema $column): ColumnSchema => new ColumnSchema(
                $column->name,
                in_array($column->type, [DataType::DATE, DataType::DATETIME], true) ? DataType::STRING : $column->type,
                $column->nullable, $column->generated, $column->hasDefault, $column->nativeType,
            ), $table->columns);
        $engine = new QueryEngine(new TableSchema(
                $table->table, $columns, $table->primaryKey, $table->uniqueKeys, $table->schema,
            ));
        return [$table, $engine, $engine->validateQuery($operation, $query)];

    }

    private function filter(?array $filter, TableSchema $table, array &$parameters): string
    {

        if ($filter === null || $filter === ['all' => true]) {
            return 'TRUE';
        }
        if (!array_is_list($filter)) {

            $operator = array_key_first($filter);
            if ($operator === 'not') {
                return '(NOT ' . $this->filter($filter[$operator], $table, $parameters) . ')';
            }
            $parts = [];
            foreach ($filter[$operator] as $child) {
                $parts[] = $this->filter($child, $table, $parameters);
            }
            return '(' . implode($operator === 'and' ? ' AND ' : ' OR ', $parts) . ')';

        }

        $column = $table->getColumnSchema($filter[0]);
        $expression = $this->formatColumnExpression($column);
        $operator = $filter[1];
        if (in_array($operator, ['is_null', 'is_not_null'], true)) {
            return $expression . ($operator === 'is_null' ? ' IS NULL' : ' IS NOT NULL');
        }
        $values = in_array($operator, ['in', 'not_in'], true) ? $filter[2] : [$filter[2]];
        foreach ($values as $value) {
            $parameters[] = $this->encode($column, $value);
        }
        return in_array($operator, ['in', 'not_in'], true)
        ? $expression . ($operator === 'in' ? ' IN (' : ' NOT IN (')
        . implode(', ', array_fill(0, count($values), '?')) . ')'
        : $expression . ' ' . $operator . ' ?';

    }

    private function encode(ColumnSchema $column, mixed $value): array
    {

        if ($column->type === DataType::BINARY && $value !== null) {
            return $this->formatBinaryParameter($value);
        }
        if ($column->type === DataType::JSON && $value !== null) {
            try {
                $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            } catch (JsonException $error) {
                throw new InvalidDataException('Value cannot be encoded as JSON.', 0, $error);
            }
        }
        $type = match (true) {
            $value === null => PDO::PARAM_NULL,
            is_bool($value) => PDO::PARAM_BOOL,
            is_int($value) => PDO::PARAM_INT,
            default => PDO::PARAM_STR,
        };
        return [$value, $type];

    }

    private function decodeRow(TableSchema $table, array $row): array
    {

        foreach ($row as $name => $value) {

            if ($value === null) {
                continue;
            }
            $type = $table->getColumnSchema($name)->type;
            if ($type === DataType::JSON) {
                try {
                    $row[$name] = json_decode($value, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                } catch (JsonException $error) {
                    throw new InvalidDataException('Invalid JSON returned by the database.', 0, $error);
                }
            } elseif ($type === DataType::INTEGER) {
                $row[$name] = $this->integer($value);
            } elseif ($type === DataType::FLOAT) {
                $row[$name] = (float) $value;
                if (!is_finite($row[$name])) {
                    throw new InvalidDataException('Non-finite database float.');
                }
            } elseif ($type === DataType::BOOLEAN) {
                $row[$name] = $value === true || $value === 't' || $value === '1' || $value === 1;
            } elseif ($type === DataType::BINARY && is_resource($value)) {
                $row[$name] = stream_get_contents($value);
                fclose($value);
            } elseif (in_array($type, [DataType::DECIMAL, DataType::STRING, DataType::DATE, DataType::DATETIME], true)) {
                $row[$name] = (string) $value;
            }

        }
        return $row;

    }

    private function integer(mixed $value): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw new InvalidDataException('Database integer is outside the PHP integer range.');
        }
        return $integer;
    }

    protected function execute(string $sql, array $parameters = []): PDOStatement
    {

        try {

            $statement = $this->connection->prepare($sql);
            foreach ($parameters as $position => [$value, $type]) {
                $statement->bindValue($position + 1, $value, $type);
            }
            $statement->execute();
            return $statement;

        } catch (PDOException $error) {

            throw $this->mapDatabaseException($error);
        }

    }

    private function id(string $table, ?string $schema): string
    {
        self::quote($table);
        self::quote($schema ?? $this->defaultSchema);
        return serialize([$schema ?? $this->defaultSchema, $table]);
    }

    private function tableSql(TableSchema $table): string
    {
        return self::quote($table->schema ?? $this->defaultSchema) . '.' . self::quote($table->table);
    }

    protected static function quote(string $identifier): string
    {
        if ($identifier === '' || str_contains($identifier, "\0")) {
            throw new InvalidQueryException('Invalid SQL identifier.');
        }
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

}
