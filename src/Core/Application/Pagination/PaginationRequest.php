<?php

namespace App\Core\Application\Pagination;

use InvalidArgumentException;

final readonly class PaginationRequest
{
    public function __construct(
        public int $pageSize,
        public ?string $cursorToken = null,
    ) {
        if ($pageSize < 1 || $pageSize > 100) {
            throw new InvalidArgumentException('Pagination page size must be between 1 and 100.');
        }
    }
}
