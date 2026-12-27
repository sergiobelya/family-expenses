<?php

namespace App\Presentation\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimStatus;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use InvalidArgumentException;
use LogicException;

readonly class TelegramUpdateProcessor
{
    public function __construct(
        private TelegramUpdateRouter $updateRouter,
        private TelegramUpdateInboxStoreInterface $inboxStore,
        private TelegramApiClientInterface $telegramClient,
    ) {}

    public function process(TelegramUpdate $update): TelegramUpdateProcessingResult
    {
        if ($update->updateId < 1) {
            throw new InvalidArgumentException('Telegram update must have a positive update_id.');
        }

        $claimResult = $this->inboxStore->claim($update->updateId);
        if ($claimResult->status === TelegramUpdateInboxClaimStatus::PROCESSED) {
            return TelegramUpdateProcessingResult::DUPLICATE;
        }

        if ($claimResult->status === TelegramUpdateInboxClaimStatus::IN_PROGRESS) {
            return TelegramUpdateProcessingResult::IN_PROGRESS;
        }

        $claim = $claimResult->claim
            ?? throw new LogicException('A claimed Telegram update must include its claim token.');

        try {
            if (!$update->isPrivateChat()) {
                if ($update->callbackQueryId !== null) {
                    $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
                }
            } else {
                $this->updateRouter->route($update);
            }

            if (!$this->inboxStore->markProcessed($claim)) {
                return TelegramUpdateProcessingResult::IN_PROGRESS;
            }

            return TelegramUpdateProcessingResult::PROCESSED;
        } finally {
            $this->inboxStore->release($claim);
        }
    }
}
