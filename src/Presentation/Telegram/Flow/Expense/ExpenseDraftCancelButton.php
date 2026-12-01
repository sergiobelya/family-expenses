<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseDraftCancelButton
{
    /**
     * @param list<array{text: string, callback: string, row?: int}> $buttons
     * @return list<array{text: string, callback: string, row?: int}>
     */
    public static function append(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        array $buttons,
        ExpenseDraftCallbackData $callbackData,
        TranslatorInterface $translator,
    ): array {
        if (self::containsCancelButton($buttons, $callbackData)) {
            return $buttons;
        }

        $row = 0;
        foreach ($buttons as $button) {
            $row = max($row, (int) ($button['row'] ?? 0) + 1);
        }
        $buttons[] = [
            'text' => $translator->trans('common.cancel', [], null, $context->language),
            'callback' => $callbackData->forDraftSession($session, CallbackActions::EXPENSE_CANCEL),
            'row' => $row,
        ];
        return $buttons;
    }

    /**
     * @param list<array{text: string, callback: string, row?: int}> $buttons
     */
    private static function containsCancelButton(
        array $buttons,
        ExpenseDraftCallbackData $callbackData,
    ): bool {
        foreach ($buttons as $button) {
            $callback = $callbackData->parse($button['callback']);
            if ($callback !== null && in_array($callback['action'], [
                CallbackActions::EXPENSE_CANCEL,
                CallbackActions::EXPENSE_CANCEL_YES,
                CallbackActions::EXPENSE_CANCEL_NO,
            ], true)) {
                return true;
            }
        }
        return false;
    }
}
