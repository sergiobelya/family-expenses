<?php

namespace App\Presentation\Telegram\ExceptionMapper;

use App\Core\Application\Pagination\StalePaginationCursorException;
use Symfony\Component\Translation\TranslatableMessage;
use Throwable;

final readonly class PaginationExceptionMapper implements ExceptionMapperInterface
{
    #[\Override]
    public function supports(Throwable $exception): bool
    {
        return $exception instanceof StalePaginationCursorException;
    }

    #[\Override]
    public function map(Throwable $exception): TranslatableMessage
    {
        if (!$exception instanceof StalePaginationCursorException) {
            throw new \LogicException('PaginationExceptionMapper received an unsupported exception.');
        }

        return new TranslatableMessage('common.pagination_cursor_expired');
    }
}
