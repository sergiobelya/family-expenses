<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\Flow\Expense\DateParser;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DateParser::class)]
final class DateParserTest extends TestCase
{
    public function testTypedDateUsesTheFamilyTimezone(): void
    {
        $timezone = new DateTimeZone('Pacific/Kiritimati');
        $result = (new DateParser())->parse('2026-11-29', $timezone);

        if (!isset($result['date'])) {
            self::fail('Expected the valid date to be parsed.');
        }
        self::assertSame('Pacific/Kiritimati', $result['date']->getTimezone()->getName());
        self::assertSame('2026-11-29', $result['date']->format('Y-m-d'));
    }

    public function testItRejectsFutureDateInFamilyTimezone(): void
    {
        $timezone = new DateTimeZone('Pacific/Kiritimati');
        $tomorrow = (new \DateTimeImmutable('tomorrow', $timezone))->format('Y-m-d');

        self::assertSame(['error' => 'date.future'], (new DateParser())->parse($tomorrow, $timezone));
    }
}
