<?php

namespace App\Core\Infrastructure\Outbox;

use App\Core\Application\Messenger\CommandFence;
use Symfony\Component\Messenger\Stamp\StampInterface;

final readonly class CommandFenceStamp implements StampInterface
{
    public function __construct(public CommandFence $fence) {}
}
