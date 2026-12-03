<?php

namespace App\Core\Application\Pagination;

use RuntimeException;

final class StalePaginationCursorException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The pagination cursor is expired, invalid, or belongs to another result scope.');
    }
}
