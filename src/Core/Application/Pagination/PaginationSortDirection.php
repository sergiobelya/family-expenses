<?php

namespace App\Core\Application\Pagination;

enum PaginationSortDirection: string
{
    case ASC = 'ASC';
    case DESC = 'DESC';

    public function reversed(): self
    {
        return $this === self::ASC ? self::DESC : self::ASC;
    }
}
