<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class ExpenseReportCallbackDataTest extends TestCase
{
    public function testRoundTripsCallbackWithinTelegramLengthLimit(): void
    {
        $data = new ExpenseReportCallbackData();
        $sessionId = Uuid::v7()->toRfc4122();
        $callback = $data->build('mc', $sessionId, 123456, 'EUR');

        self::assertLessThanOrEqual(64, strlen($callback));
        $parsed = $data->parse($callback);
        self::assertNotNull($parsed);
        self::assertSame('mc', $parsed->action);
        self::assertSame($sessionId, $parsed->sessionId);
        self::assertSame(123456, $parsed->revision);
        self::assertSame('EUR', $parsed->value);
    }

    public function testRejectsMalformedAndOversizedCallbacks(): void
    {
        $data = new ExpenseReportCallbackData();

        self::assertNull($data->parse('rp:unknown:' . Uuid::v7()->toRfc4122() . ':1'));
        self::assertNull($data->parse('rp:x:not-a-uuid:1'));
        self::assertNull($data->parse('rp:x:' . Uuid::v7()->toRfc4122() . ':1:' . str_repeat('A', 65)));
    }

    public function testRoundTripsLowercaseGroupingValues(): void
    {
        $data = new ExpenseReportCallbackData();
        $parsed = $data->parse($data->build('g', Uuid::v7()->toRfc4122(), 2, 'entire_period'));

        self::assertNotNull($parsed);
        self::assertSame('entire_period', $parsed->value);
    }
}
