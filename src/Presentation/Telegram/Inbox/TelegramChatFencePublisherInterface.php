<?php

namespace App\Presentation\Telegram\Inbox;

use App\Core\Application\Messenger\CommandFence;

interface TelegramChatFencePublisherInterface
{
    public function publish(CommandFence $fence, int $ttlSeconds): int;
}
