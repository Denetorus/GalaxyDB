<?php
declare(strict_types=1);
namespace Galaxy\DB;
final readonly class TableReference
{
    public function __construct(public string $name, public ?string $schema = null) {
    }
}
