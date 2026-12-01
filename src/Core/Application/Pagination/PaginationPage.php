<?php

namespace App\Core\Application\Pagination;

use InvalidArgumentException;

/**
 * @template T
 */
final readonly class PaginationPage
{
    /**
     * @param list<T> $items
     */
    public function __construct(
        public array $items,
        public int $pageNumber,
        public int $pageSize,
        public bool $hasPrevious,
        public bool $hasNext,
        public ?string $previousCursor,
        public ?string $nextCursor,
        public ?int $totalCount,
    ) {
        if ($pageNumber < 1 || $pageSize < 1 || ($totalCount !== null && $totalCount < 0)) {
            throw new InvalidArgumentException('Pagination page values must be valid and non-negative.');
        }
        if ($hasPrevious !== ($previousCursor !== null) || $hasNext !== ($nextCursor !== null)) {
            throw new InvalidArgumentException('Pagination controls must match their cursor references.');
        }
    }

    public function totalPages(): ?int
    {
        return $this->totalCount === null ? null : max(1, (int) ceil($this->totalCount / $this->pageSize));
    }
}
