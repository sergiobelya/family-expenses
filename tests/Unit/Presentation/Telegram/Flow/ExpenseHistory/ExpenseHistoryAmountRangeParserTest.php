<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Expense\Application\Validation\ExpenseAmountValidator;
use App\Presentation\Telegram\Flow\Expense\AmountParser;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryAmountRangeParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseHistoryAmountRangeParser::class)]
final class ExpenseHistoryAmountRangeParserTest extends TestCase
{
    private ExpenseHistoryAmountRangeParser $parser;

    #[\Override]
    protected function setUp(): void
    {
        $this->parser = new ExpenseHistoryAmountRangeParser(
            new AmountParser(new ExpenseAmountValidator()),
        );
    }

    public function testItParsesInclusiveAmountBoundsToMinorUnits(): void
    {
        $range = $this->parser->parse('10.25 - 50.00', 'PLN');

        self::assertSame('1025', $range->fromMinorUnits);
        self::assertSame('5000', $range->toMinorUnits);
    }

    public function testItRejectsAnIncompleteRange(): void
    {
        try {
            $this->parser->parse('10.00', 'PLN');
            self::fail('Expected an incomplete-range validation error.');
        } catch (InvalidValueException $exception) {
            self::assertSame(ErrorType::EXPENSE_SEARCH_AMOUNT_RANGE_INCOMPLETE, $exception->errorType);
        }
    }

    public function testItRejectsReversedBounds(): void
    {
        try {
            $this->parser->parse('50.00 - 10.00', 'PLN');
            self::fail('Expected a reversed-range validation error.');
        } catch (InvalidValueException $exception) {
            self::assertSame(ErrorType::EXPENSE_SEARCH_AMOUNT_RANGE_INVALID, $exception->errorType);
        }
    }
}
