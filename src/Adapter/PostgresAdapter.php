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

class PostgresAdapter extends PdoAdapter
{

    /** @param list<TableSchema> $tables */
    public function __construct(PDO $connection, array $tables, string $defaultSchema = 'public')
    {

        if ($connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || !array_is_list($tables)) {
            throw new InvalidArgumentException('A PostgreSQL PDO connection and a schema list are required.');
        }
        parent::__construct($connection, $tables, $defaultSchema);
        $connection->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

    }

    public function getSourceDescription(): SourceDescription
    {

        return $this->describeSource('GalaxyDB PostgreSQL', [
                'Schema metadata is supplied by the application; introspection lists configured, existing tables only.',
                'No DDL, joins, arbitrary SQL or adapter transaction API. A supplied PDO transaction is respected.',
                'Each write is one SQL statement. Upsert conflicts use the declared primary key.',
                'JSON comparisons and sorting are unsupported. String ordering uses PostgreSQL C collation.',
                'Date/time values are strings; PostgreSQL checks their native validity. Defaults are resolved by PostgreSQL.',
                'Integers must fit PHP int; decimals remain strings. SELECT is buffered; order requires explicit orderBy.',
            ]);

    }

    protected function tableExists(string $table, string $schema): bool
    {

        return (bool) $this->execute(
            'SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?)',
            [[$schema, PDO::PARAM_STR], [$table, PDO::PARAM_STR]],
        )->fetchColumn();

    }

    protected function formatPaginationSql(?int $limit, int $offset): string
    {
        return ($limit === null ? '' : ' LIMIT ' . $limit) . ' OFFSET ' . $offset;
    }

    protected function formatColumnExpression(ColumnSchema $column): string
    {
        $quoted = self::quote($column->name);
        return $column->type === DataType::STRING && !in_array($column->nativeType, ['uuid'], true)
        ? $quoted . ' COLLATE "C"' : $quoted;
    }

    protected function formatBinaryParameter(string $value): array
    {
        return ['\x' . bin2hex($value), PDO::PARAM_STR];
    }

    protected function mapDatabaseException(PDOException $error): Throwable
    {

        $state = substr((string) $error->getCode(), 0, 2);
        return match ($state) {
            '23' => new ConstraintViolationException('PostgreSQL constraint violation.', 0, $error),
            '22' => new InvalidDataException('PostgreSQL rejected a value.', 0, $error),
            '42' => new InvalidQueryException('PostgreSQL rejected the query or table definition.', 0, $error),
            default => new SourceUnavailableException('PostgreSQL operation failed.', 0, $error),
        };

    }

}
