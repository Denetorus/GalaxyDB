<?php
declare(strict_types=1);
namespace Galaxy\DB;
final readonly class SourceDescription
{

    /** @param array<string,OperationSupport> $operations @param list<string> $limitations */
    public function __construct(
        public string $name,
        public string $description,
        public ?string $defaultSchema,
        public array $operations,
        public array $limitations = [],
    ) {
    }

}
