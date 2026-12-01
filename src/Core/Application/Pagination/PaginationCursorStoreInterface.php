<?php

namespace App\Core\Application\Pagination;

interface PaginationCursorStoreInterface
{
    public function store(PaginationScope $scope, KeysetCursor $cursor): string;

    public function load(string $token, PaginationScope $scope): ?KeysetCursor;
}
