<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Presentation\Telegram\Flow\Expense\DateParser;
use DateTimeZone;

final readonly class ExpenseHistoryDateRangeParser
{
    public function __construct(private DateParser $dateParser) {}

    public function parse(string $raw, DateTimeZone $timezone): ExpenseHistoryDateRangeResult
    {
        $dates = preg_split('/\s+-\s+/u', trim($raw));
        if ($dates === false || count($dates) < 1 || count($dates) > 2) {
            return ExpenseHistoryDateRangeResult::failure('date.invalid');
        }

        $fromResult = $this->dateParser->parse($dates[0], $timezone);
        $toResult = $this->dateParser->parse($dates[1] ?? $dates[0], $timezone);
        if (!isset($fromResult['date'])) {
            return ExpenseHistoryDateRangeResult::failure($fromResult['error']);
        }
        if (!isset($toResult['date'])) {
            return ExpenseHistoryDateRangeResult::failure($toResult['error']);
        }

        $from = $fromResult['date']->setTime(0, 0);
        $to = $toResult['date']->setTime(23, 59, 59, 999999);
        if ($from > $to) {
            return ExpenseHistoryDateRangeResult::failure('expense.history.date_range_invalid');
        }

        return ExpenseHistoryDateRangeResult::success(new ExpenseHistoryDateRange($from, $to));
    }
}
