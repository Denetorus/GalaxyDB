<?php
declare(strict_types=1);
namespace Galaxy\DB;

use InvalidArgumentException;

final readonly class WriteResult
{

    public function __construct(public ?int $affectedRows, public ?array $key = null)
    {
        if ($affectedRows !== null && $affectedRows < 0) {
            throw new InvalidArgumentException('Negative row count.');
        }
    }

}
