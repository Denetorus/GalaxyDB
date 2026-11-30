<?php
declare(strict_types=1);
namespace Galaxy\DB;

use InvalidArgumentException;
use Galaxy\DB\Exception\ColumnNotFoundException;

final readonly class TableSchema
{

    /** @param list<ColumnSchema> $columns @param list<string> $primaryKey @param list<UniqueKey> $uniqueKeys */
    public function __construct(
        public string $table,
        public array $columns,
        public array $primaryKey = [],
        public array $uniqueKeys = [],
        public ?string $schema = null,
    ) {

        if ($table === ''
            || $schema === ''
            || !array_is_list(
                $columns
            )
            || $columns === []
            || !array_is_list(
                $primaryKey
            )
            || !array_is_list(
                $uniqueKeys
            )) {
            throw new InvalidArgumentException('Invalid table schema.');
        }

        $names=[];
        foreach ($columns as $column) {
            if (!$column instanceof ColumnSchema || in_array($column->name,$names,true)) {
                throw new InvalidArgumentException('Invalid or duplicate column.');
            }
            $names[]=$column->name;
        }

        if (count(array_unique($primaryKey)) !== count($primaryKey)) {
            throw new InvalidArgumentException('Duplicate primary key column.');
        }
        foreach ($primaryKey as $name) {
            if (!is_string($name) || !in_array($name,$names,true) || $this->getColumnSchema($name)->nullable) {
                throw new InvalidArgumentException('Invalid primary key.');
            }
        }

        foreach ($uniqueKeys as $key) {

            if (!$key instanceof UniqueKey) {
                throw new InvalidArgumentException('Invalid unique key.');
            }
            foreach ($key->columns as $name) {
                if (!in_array($name,$names,true)) {
                    throw new InvalidArgumentException('Unknown unique key column.');
                }
            }

        }

    }

    public function getColumnSchema(string $name): ColumnSchema
    {

        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }
        throw new ColumnNotFoundException('Unknown column: ' . $name);

    }

}
