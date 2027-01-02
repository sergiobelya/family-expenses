<?php

namespace App\Presentation\Telegram\Console\Sleeper;

final readonly class NativeSleeper implements SleeperInterface
{
    #[\Override]
    public function sleep(int $seconds): void
    {
        sleep($seconds);
    }
}
