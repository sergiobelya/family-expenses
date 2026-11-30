<?php

namespace App\Tests\Support\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseSaveScreen;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseSaveScreenFactory
{
    public static function create(
        ExpenseDraftScreen $draftScreen,
        TelegramApiClientInterface $telegram,
        TranslatorInterface $translator,
    ): ExpenseSaveScreen {
        $formatter = new MoneyAmountFormatter();
        return new ExpenseSaveScreen(
            $draftScreen,
            new ExpenseDraftCallbackData(),
            new ExpenseCardRenderer($telegram, $translator, $formatter),
            $formatter,
            $telegram,
            $translator,
        );
    }
}
