<?php

declare(strict_types=1);

namespace App\Tests\Unit\Presentation\Telegram;

use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TelegramUpdateIdempotencyKeyTest extends TestCase
{
    public function testCreatesStablePurposeScopedKeysAndTokens(): void
    {
        $key = TelegramUpdateIdempotencyKey::forUpdate(123456, 'expense.add');

        self::assertSame('telegram-update:123456:expense.add', $key);
        self::assertSame(
            TelegramUpdateIdempotencyKey::tokenForUpdate(123456, 'reports.export.csv'),
            TelegramUpdateIdempotencyKey::tokenForUpdate(123456, 'reports.export.csv'),
        );
        self::assertNotSame(
            TelegramUpdateIdempotencyKey::tokenForUpdate(123456, 'reports.export.csv'),
            TelegramUpdateIdempotencyKey::tokenForUpdate(123456, 'reports.export.xlsx'),
        );
    }

    public function testRejectsInvalidUpdateIdOrPurpose(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TelegramUpdateIdempotencyKey::forUpdate(0, 'expense.add');
    }

    public function testRejectsInvalidPurpose(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TelegramUpdateIdempotencyKey::forUpdate(1, 'Expense.Add');
    }
}
