<?php

namespace App\Tests\Unit\Presentation\Telegram\DTO;

use App\Presentation\Telegram\DTO\TelegramUpdate;
use PHPUnit\Framework\TestCase;

final class TelegramUpdateTest extends TestCase
{
    public function testComposesTelegramDisplayNameFromFirstAndLastNames(): void
    {
        $update = TelegramUpdate::fromArray([
            'message' => [
                'from' => [
                    'id' => 123456,
                    'first_name' => ' Ada ',
                    'last_name' => 'Lovelace ',
                ],
            ],
        ]);

        self::assertSame('Ada Lovelace', $update->displayName());
    }

    public function testReturnsNullWhenTelegramNamesAreBlank(): void
    {
        $update = TelegramUpdate::fromArray([
            'message' => [
                'from' => [
                    'id' => 123456,
                    'first_name' => '  ',
                    'last_name' => '',
                ],
            ],
        ]);

        self::assertNull($update->displayName());
    }
}
