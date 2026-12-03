<?php

namespace App\Tests\Unit\Presentation\Telegram\ExceptionMapper;

use App\Core\Application\Pagination\StalePaginationCursorException;
use App\Presentation\Telegram\ExceptionMapper\PaginationExceptionMapper;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PaginationExceptionMapperTest extends TestCase
{
    public function testMapsStaleCursorToLocalizedMessage(): void
    {
        $mapper = new PaginationExceptionMapper();
        $exception = new StalePaginationCursorException();

        self::assertTrue($mapper->supports($exception));
        self::assertFalse($mapper->supports(new RuntimeException()));

        $message = (new MapExceptionToTranslatableMessage([$mapper]))($exception);

        self::assertSame('common.pagination_cursor_expired', $message->getMessage());
    }
}
