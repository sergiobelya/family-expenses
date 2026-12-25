<?php

namespace App\Tests\Unit\Presentation\Telegram\Client;

use App\Presentation\Telegram\Client\TelegramBotTokenRedactionProcessor;
use App\Presentation\Telegram\Client\TelegramBotTokenRedactor;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TelegramBotTokenRedactionProcessor::class)]
final class TelegramBotTokenRedactionProcessorTest extends TestCase
{
    public function testRedactsTokenFromHttpClientLogMessageAndContext(): void
    {
        $botToken = '123456:sentinel-secret-token';
        $url = sprintf('https://api.telegram.org/bot%s/sendMessage', $botToken);
        $processor = new TelegramBotTokenRedactionProcessor(new TelegramBotTokenRedactor($botToken));
        $record = new LogRecord(
            new DateTimeImmutable('2026-12-25T12:00:00+00:00'),
            'http_client',
            Level::Info,
            sprintf('Request: "POST %s"', $url),
            ['url' => $url],
        );

        $redacted = $processor($record);

        self::assertStringNotContainsString($botToken, $redacted->message);
        self::assertStringNotContainsString($botToken, $redacted->context['url']);
        self::assertStringContainsString('/bot[REDACTED]/sendMessage', $redacted->message);
        self::assertSame($url, $record->context['url']);
    }
}
