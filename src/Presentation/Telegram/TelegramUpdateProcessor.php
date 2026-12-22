<?php

namespace App\Presentation\Telegram;

use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use InvalidArgumentException;

readonly class TelegramUpdateProcessor
{
    public function __construct(
        private TelegramUpdateRouter $updateRouter,
        private TelegramUpdateInboxStoreInterface $inboxStore,
    ) {}

    public function process(TelegramUpdate $update): bool
    {
        if ($update->updateId < 1) {
            throw new InvalidArgumentException('Telegram update must have a positive update_id.');
        }

        if (!$this->inboxStore->recordIfUnprocessed($update->updateId)) {
            return false;
        }

        $this->updateRouter->route($update);
        $this->inboxStore->markProcessed($update->updateId);

        return true;
    }
}
