<?php

namespace App\Presentation\Telegram\Keyboard;

final readonly class FamilyCurrencySelectorPage
{
    /**
     * @param array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} $keyboard
     */
    public function __construct(
        public array $keyboard,
        public int $page,
        public int $totalPages,
        public bool $hasResults,
    ) {}
}
