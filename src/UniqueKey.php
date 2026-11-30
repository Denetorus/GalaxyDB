<?php
declare(strict_types=1);
namespace Galaxy\DB;

use InvalidArgumentException;

final readonly class UniqueKey
{

    /** @param non-empty-list<string> $columns */
    public function __construct(public array $columns, public ?string $name = null)
    {

        if ($columns === [] || !array_is_list($columns)) {
            throw new InvalidArgumentException('Expected a nonempty column list.');
        }
        foreach ($columns as $column) {
            if (!is_string($column) || $column === '') {
                throw new InvalidArgumentException('Invalid key column.');
            }
        }
        if (count(array_unique($columns)) !== count($columns)) {
            throw new InvalidArgumentException('Duplicate key column.');
        }

    }

}
