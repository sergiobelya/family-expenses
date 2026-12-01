<?php

namespace App\Tests\Unit\Presentation\Telegram\Pagination;

use App\Core\Application\Pagination\PaginationPage;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\Pagination\TelegramPaginationKeyboard;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TelegramPaginationKeyboard::class)]
final class TelegramPaginationKeyboardTest extends TestCase
{
    public function testAppendsOnlyAvailableNavigationButtonsAsTheirOwnRow(): void
    {
        $keyboard = new InlineKeyboardBuilder();
        $keyboard->button('Filter', 'history:filter');
        $page = new PaginationPage([], 2, 10, true, true, 'prev-token', 'next-token', 25);

        (new TelegramPaginationKeyboard())->append(
            $keyboard,
            $page,
            '‹ Previous',
            'history:page:',
            'Next ›',
            'history:page:',
        );

        self::assertSame([
            'inline_keyboard' => [
                [['text' => 'Filter', 'callback_data' => 'history:filter']],
                [
                    ['text' => '‹ Previous', 'callback_data' => 'history:page:prev-token'],
                    ['text' => 'Next ›', 'callback_data' => 'history:page:next-token'],
                ],
            ],
        ], $keyboard->toArray());
    }

    public function testDoesNotAddNavigationButtonsWhenThereAreNoCursors(): void
    {
        $keyboard = new InlineKeyboardBuilder();

        (new TelegramPaginationKeyboard())->append(
            $keyboard,
            new PaginationPage([], 1, 10, false, false, null, null, null),
            '‹ Previous',
            '',
            'Next ›',
            '',
        );

        self::assertSame(['inline_keyboard' => []], $keyboard->toArray());
    }

    public function testRequiresCallbackPrefixForAnAvailableCursor(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TelegramPaginationKeyboard())->append(
            new InlineKeyboardBuilder(),
            new PaginationPage([], 2, 10, true, false, 'prev-token', null, null),
            '‹ Previous',
            '',
            'Next ›',
            '',
        );
    }

    public function testRejectsCallbackDataLongerThanTelegramLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TelegramPaginationKeyboard())->append(
            new InlineKeyboardBuilder(),
            new PaginationPage([], 2, 10, true, false, str_repeat('x', 43), null, null),
            '‹ Previous',
            str_repeat('p', 22),
            'Next ›',
            '',
        );
    }
}
