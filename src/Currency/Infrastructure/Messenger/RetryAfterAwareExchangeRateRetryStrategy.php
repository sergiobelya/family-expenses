<?php

namespace App\Currency\Infrastructure\Messenger;

use App\Currency\Application\Exception\ExchangeRateProviderException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Throwable;

final readonly class RetryAfterAwareExchangeRateRetryStrategy implements RetryStrategyInterface
{
    public function __construct(
        private RetryStrategyInterface $fallbackRetryStrategy,
        private ClockInterface $clock,
        private int $maximumRetryAfterMilliseconds,
    ) {
        if ($maximumRetryAfterMilliseconds < 1) {
            throw new InvalidArgumentException('The maximum Retry-After delay must be positive.');
        }
    }

    #[\Override]
    public function isRetryable(Envelope $message, ?Throwable $throwable = null): bool
    {
        if (!$this->fallbackRetryStrategy->isRetryable($message, $throwable)) {
            return false;
        }

        $retryAfterMilliseconds = $this->retryAfterMilliseconds($throwable);

        return $retryAfterMilliseconds === null
            || $retryAfterMilliseconds <= $this->maximumRetryAfterMilliseconds;
    }

    #[\Override]
    public function getWaitingTime(Envelope $message, ?Throwable $throwable = null): int
    {
        $backoffMilliseconds = $this->fallbackRetryStrategy->getWaitingTime($message, $throwable);
        $retryAfterMilliseconds = $this->retryAfterMilliseconds($throwable);

        if ($retryAfterMilliseconds === null) {
            return $backoffMilliseconds;
        }

        return max($backoffMilliseconds, min($retryAfterMilliseconds, $this->maximumRetryAfterMilliseconds));
    }

    private function retryAfterMilliseconds(?Throwable $throwable): ?int
    {
        while ($throwable !== null) {
            if ($throwable instanceof ExchangeRateProviderException && $throwable->retryAfter !== null) {
                return $this->parseRetryAfter($throwable->retryAfter);
            }

            $throwable = $throwable->getPrevious();
        }

        return null;
    }

    private function parseRetryAfter(string $retryAfter): ?int
    {
        $retryAfter = trim($retryAfter);
        if ($retryAfter === '') {
            return null;
        }

        if (ctype_digit($retryAfter)) {
            $seconds = ltrim($retryAfter, '0');
            if ($seconds === '') {
                return 0;
            }

            $maximumSeconds = (string) intdiv(PHP_INT_MAX, 1000);
            if (
                strlen($seconds) > strlen($maximumSeconds)
                || (strlen($seconds) === strlen($maximumSeconds) && strcmp($seconds, $maximumSeconds) > 0)
            ) {
                return PHP_INT_MAX;
            }

            return (int) $seconds * 1000;
        }

        $retryAt = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \\G\\M\\T', $retryAfter, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $retryAt === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            return null;
        }

        return max(0, ($retryAt->getTimestamp() - $this->clock->now()->getTimestamp()) * 1000);
    }
}
