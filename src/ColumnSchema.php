<?php
declare(strict_types=1);
namespace Galaxy\DB;

use InvalidArgumentException;

final readonly class ColumnSchema
{

    public function __construct(
        public string $name,
        public DataType $type,
        public bool $nullable = false,
        public bool $generated = false,
        public bool $hasDefault = false,
        public ?string $nativeType = null,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Column name must not be empty.');
        }
    }

}
