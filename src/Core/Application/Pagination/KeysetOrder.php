<?php

namespace App\Core\Application\Pagination;

use InvalidArgumentException;

final readonly class KeysetOrder
{
    public function __construct(
        public string $expression,
        public string $resultAlias,
        public PaginationSortDirection $direction,
        public bool $uniqueTieBreaker = false,
    ) {
        if (!self::isQualifiedIdentifier($expression)) {
            throw new InvalidArgumentException('Keyset ordering expressions must be qualified SQL identifiers.');
        }

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $resultAlias)) {
            throw new InvalidArgumentException('The keyset result alias must be a SQL identifier.');
        }
    }

    public static function isQualifiedIdentifier(string $value): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*$/D', $value) === 1;
    }
}
