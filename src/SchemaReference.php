<?php
declare(strict_types=1);
namespace Galaxy\DB;
final readonly class SchemaReference
{
    public function __construct(public string $name) {
    }
}
