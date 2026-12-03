<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryAction;
use App\Presentation\Telegram\Flow\ExpenseHistory\ParseExpenseHistoryCallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ParseExpenseHistoryCallback::class)]
final class ParseExpenseHistoryCallbackTest extends TestCase
{
    public function testItParsesFilterSelectorPages(): void
    {
        $callback = (new ParseExpenseHistoryCallback())(CallbackActions::EXPENSE_HISTORY_FILTER_PAGE_PREFIX . 'store:2');

        self::assertNotNull($callback);
        self::assertSame(ExpenseHistoryAction::FILTER_PAGE, $callback->action);
        self::assertSame('store', $callback->value);
        self::assertSame(2, $callback->page);
    }

    public function testItRejectsMalformedFilterSelectorPages(): void
    {
        $callback = (new ParseExpenseHistoryCallback())(CallbackActions::EXPENSE_HISTORY_FILTER_PAGE_PREFIX . 'unknown:2');

        self::assertNull($callback);
    }
}
