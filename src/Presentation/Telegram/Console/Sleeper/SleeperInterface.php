<?php

namespace App\Presentation\Telegram\Console\Sleeper;

interface SleeperInterface
{
    public function sleep(int $seconds): void;
}
