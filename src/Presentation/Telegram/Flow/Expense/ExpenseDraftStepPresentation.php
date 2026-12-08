<?php

namespace App\Presentation\Telegram\Flow\Expense;

final readonly class ExpenseDraftStepPresentation
{
    /**
     * @param list<array{text: string, callback: string, row?: int}> $buttons
     */
    public function __construct(
        public string $prompt,
        public array $buttons,
    ) {}
}
