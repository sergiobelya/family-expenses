<?php

namespace App\Tests\Unit\Currency\Infrastructure\Messenger;

use App\Currency\Application\Exception\ExchangeRateProviderException;
use App\Currency\Application\Exception\ExchangeRateProviderFailureReason;
use App\Currency\Infrastructure\Messenger\RetryAfterAwareExchangeRateRetryStrategy;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;

final class RetryAfterAwareExchangeRateRetryStrategyTest extends TestCase
{
    public function testWaitsForDeltaSecondsRetryAfterWhenItExceedsTheBackoff(): void
    {
        $strategy = $this->createStrategy();
        $failure = $this->failure('120');

        self::assertTrue($strategy->isRetryable(new Envelope(new \stdClass()), $failure));
        self::assertSame(120_000, $strategy->getWaitingTime(new Envelope(new \stdClass()), $failure));
    }

    public function testAcceptsDeltaSecondsWithLeadingZeroes(): void
    {
        $strategy = $this->createStrategy();

        self::assertSame(120_000, $strategy->getWaitingTime(new Envelope(new \stdClass()), $this->failure('00120')));
    }

    public function testWaitsForHttpDateRetryAfter(): void
    {
        $now = new DateTimeImmutable('2026-12-08T10:00:00+00:00');
        $strategy = $this->createStrategy($now);
        $failure = $this->failure($now->modify('+90 seconds')->format('D, d M Y H:i:s \\G\\M\\T'));

        self::assertSame(90_000, $strategy->getWaitingTime(new Envelope(new \stdClass()), $failure));
    }

    public function testUsesExponentialBackoffForInvalidRetryAfter(): void
    {
        $strategy = $this->createStrategy();
        $failure = $this->failure('not-a-date');

        self::assertTrue($strategy->isRetryable(new Envelope(new \stdClass()), $failure));
        self::assertSame(1_000, $strategy->getWaitingTime(new Envelope(new \stdClass()), $failure));
    }

    public function testDoesNotRetryWhenRetryAfterExceedsTheConfiguredMaximum(): void
    {
        $strategy = $this->createStrategy();

        self::assertFalse($strategy->isRetryable(new Envelope(new \stdClass()), $this->failure('301')));
    }

    private function createStrategy(?DateTimeImmutable $now = null): RetryAfterAwareExchangeRateRetryStrategy
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn($now ?? new DateTimeImmutable('2026-12-08T10:00:00+00:00'));

        return new RetryAfterAwareExchangeRateRetryStrategy(
            new MultiplierRetryStrategy(5, 1_000, 2, 60_000, 0),
            $clock,
            300_000,
        );
    }

    private function failure(string $retryAfter): RuntimeException
    {
        return new RuntimeException(
            'Message handler failed.',
            0,
            new ExchangeRateProviderException(
                ExchangeRateProviderFailureReason::HTTP_ERROR,
                statusCode: 429,
                retryAfter: $retryAfter,
            ),
        );
    }
}
