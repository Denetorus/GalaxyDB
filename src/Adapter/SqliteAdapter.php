<?php
declare(strict_types=1);

namespace Galaxy\DB\Adapter;

use Galaxy\DB\ColumnSchema;
use Galaxy\DB\DataType;
use Galaxy\DB\Exception\ConstraintViolationException;
use Galaxy\DB\Exception\InvalidDataException;
use Galaxy\DB\Exception\InvalidQueryException;
use Galaxy\DB\Exception\SourceUnavailableException;
use Galaxy\DB\Internal\PdoAdapter;
use Galaxy\DB\SourceDescription;
use Galaxy\DB\TableSchema;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/** Access to explicitly configured tables in the main SQLite database. */
class SqliteAdapter extends PdoAdapter
{

    /** @param list<TableSchema> $tables */
    public function __construct(PDO $connection, array $tables)
    {

        if ($connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new InvalidArgumentException('A SQLite PDO connection is required.');
        }
        foreach ($tables as $table) {
            if ($table instanceof TableSchema && !in_array($table->schema, [null, 'main'], true)) {
                throw new InvalidArgumentException('SQLite table definitions must belong to the main database.');
            }
        }
        parent::__construct($connection, $tables, 'main');

        if (version_compare((string) $connection->query('SELECT sqlite_version()')->fetchColumn(), '3.35.0', '<')) {
            throw new InvalidArgumentException('SQLite 3.35.0 or later is required.');
        }
        $connection->exec('PRAGMA foreign_keys = ON');
        if ((int) $connection->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new InvalidArgumentException('Enable SQLite foreign keys before opening a transaction.');
        }

    }

    public function getSourceDescription(): SourceDescription
    {

        return $this->describeSource('GalaxyDB SQLite', [
            'Only configured tables in the main SQLite database are accessible.',
            'No DDL, joins, arbitrary SQL or adapter transaction API. A supplied PDO transaction is respected.',
            'Each write is one SQL statement. Upsert conflicts use the declared primary key.',
            'JSON comparison and sorting are unsupported. String ordering uses SQLite BINARY collation.',
            'Date/time values are stored as text. Decimal precision depends on the physical column affinity.',
            'SELECT is buffered. Order requires explicit orderBy.',
        ]);

    }

    protected function tableExists(string $table, string $schema): bool
    {

        return (bool) $this->execute(
            "SELECT EXISTS (SELECT 1 FROM main.sqlite_schema WHERE type = 'table' AND name = ? COLLATE NOCASE)",
            [[$table, PDO::PARAM_STR]],
        )->fetchColumn();

    }

    protected function formatPaginationSql(?int $limit, int $offset): string
    {
        return ' LIMIT ' . ($limit ?? -1) . ' OFFSET ' . $offset;
    }

    protected function formatColumnExpression(ColumnSchema $column): string
    {
        $identifier = self::quote($column->name);
        return $column->type === DataType::STRING ? $identifier . ' COLLATE BINARY' : $identifier;
    }

    protected function formatBinaryParameter(string $value): array
    {
        return [$value, PDO::PARAM_LOB];
    }

    protected function mapDatabaseException(PDOException $error): Throwable
    {

        return match ((int) ($error->errorInfo[1] ?? 0) & 0xff) {
            19 => new ConstraintViolationException('SQLite constraint violation.', 0, $error),
            18, 20 => new InvalidDataException('SQLite rejected a value.', 0, $error),
            1 => new InvalidQueryException('SQLite rejected the query or table definition.', 0, $error),
            default => new SourceUnavailableException('SQLite operation failed.', 0, $error),
        };

    }

}
