<?php

namespace App\Currency\Infrastructure\Http;

final readonly class FrankfurterHttpResponse
{
    public function __construct(
        public int $statusCode,
        public string $body,
        public ?string $retryAfter,
    ) {}
}
