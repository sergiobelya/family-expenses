<?php

namespace App\Tests\Unit\Currency\Application\RateResolution;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class FixedClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now) {}

    #[\Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
