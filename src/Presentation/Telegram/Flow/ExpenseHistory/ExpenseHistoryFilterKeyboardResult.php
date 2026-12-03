<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

final readonly class ExpenseHistoryFilterKeyboardResult
{
    /**
     * @param array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} $keyboard
     * @param list<string> $optionIds
     */
    public function __construct(
        public array $keyboard,
        public array $optionIds = [],
        public int $page = 0,
    ) {}
}
