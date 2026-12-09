<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\Flow\Expense\ManualExpenseRateParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ManualExpenseRateParser::class)]
final class ManualExpenseRateParserTest extends TestCase
{
    public function testAcceptsDotAndCommaDecimalSeparators(): void
    {
        $parser = new ManualExpenseRateParser();

        self::assertSame('0.9234', (string) $parser->parse(' 0.9234 '));
        self::assertSame('1.25', (string) $parser->parse('1,25'));
    }

    #[DataProvider('invalidRates')]
    public function testRejectsInvalidRates(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ManualExpenseRateParser())->parse($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidRates(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'over precision' => ['1.1234567'];
        yield 'missing fractional digits' => ['1,'];
    }
}
