<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Presentation\Telegram\Flow\Expense\AmountParser;

final readonly class ExpenseHistoryAmountRangeParser
{
    public function __construct(private AmountParser $amountParser) {}

    public function parse(string $raw, string $currency): ExpenseHistoryAmountRange
    {
        $amounts = preg_split('/\s+-\s+/', trim($raw));
        if ($amounts === false || count($amounts) !== 2) {
            throw new InvalidValueException(ErrorType::EXPENSE_SEARCH_AMOUNT_RANGE_INCOMPLETE);
        }

        $from = $this->amountParser->parse($amounts[0], $currency)->getMinorUnits();
        $to = $this->amountParser->parse($amounts[1], $currency)->getMinorUnits();
        if (bccomp($from, $to) > 0) {
            throw new InvalidValueException(ErrorType::EXPENSE_SEARCH_AMOUNT_RANGE_INVALID);
        }

        return new ExpenseHistoryAmountRange($from, $to);
    }
}
