<?php

namespace App\Currency\Application\Exception;

use RuntimeException;
use Throwable;

final class ExchangeRateProviderException extends RuntimeException
{
    public function __construct(
        public readonly ExchangeRateProviderFailureReason $reason,
        public readonly ?int $statusCode = null,
        public readonly ?string $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct('Exchange-rate provider failure: ' . $reason->value, 0, $previous);
    }
}
