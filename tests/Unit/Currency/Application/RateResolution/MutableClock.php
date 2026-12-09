<?php

namespace App\Tests\Unit\Currency\Application\RateResolution;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class MutableClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now) {}

    #[\Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function setNow(DateTimeImmutable $now): void
    {
        $this->now = $now;
    }
}
