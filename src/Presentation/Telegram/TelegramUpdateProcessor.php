<?php

namespace App\Presentation\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimStatus;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFenceCoordinatorInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFenceLease;
use App\Presentation\Telegram\Flow\TelegramChatFenceFailureDetector;
use InvalidArgumentException;
use LogicException;
use Throwable;

readonly class TelegramUpdateProcessor
{
    public function __construct(
        private TelegramUpdateRouter $updateRouter,
        private TelegramUpdateInboxStoreInterface $inboxStore,
        private TelegramApiClientInterface $telegramClient,
        private TelegramChatFenceCoordinatorInterface $chatFenceCoordinator,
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

        $fenceLease = null;
        $claimReleasedForRetry = false;
        try {
            if (!$update->isPrivateChat()) {
                if ($update->callbackQueryId !== null) {
                    $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
                }
            } else {
                $chatId = $update->chatId;
                $telegramUserId = $update->fromUserId;
                if ($chatId === null || $chatId < 1 || $telegramUserId === null || $telegramUserId < 1) {
                    if ($update->callbackQueryId !== null) {
                        $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
                    }
                } else {
                    $fenceLease = $this->chatFenceCoordinator->tryEnter($chatId, $telegramUserId);
                    if ($fenceLease === null) {
                        $this->inboxStore->releaseForRetry($claim);
                        $claimReleasedForRetry = true;

                        return TelegramUpdateProcessingResult::IN_PROGRESS;
                    }

                    $this->updateRouter->route($update);
                }
            }

            if ($fenceLease instanceof TelegramChatFenceLease) {
                $this->chatFenceCoordinator->assertActive($fenceLease);
            }

            if (!$this->inboxStore->markProcessed($claim)) {
                return TelegramUpdateProcessingResult::IN_PROGRESS;
            }

            return TelegramUpdateProcessingResult::PROCESSED;
        } catch (Throwable $exception) {
            if (TelegramChatFenceFailureDetector::contains($exception)) {
                return TelegramUpdateProcessingResult::IN_PROGRESS;
            }

            throw $exception;
        } finally {
            try {
                if ($fenceLease instanceof TelegramChatFenceLease) {
                    $this->chatFenceCoordinator->release($fenceLease);
                }
            } finally {
                if (!$claimReleasedForRetry) {
                    $this->inboxStore->release($claim);
                }
            }
        }
    }
}
