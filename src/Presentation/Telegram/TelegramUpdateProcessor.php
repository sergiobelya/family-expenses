<?php

namespace App\Presentation\Telegram;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\TelegramChatFenceFailureDetector;
use App\Presentation\Telegram\Flow\TelegramUpdateRouter;
use App\Presentation\Telegram\Inbox\TelegramChatFenceCoordinatorInterface;
use App\Presentation\Telegram\Inbox\TelegramChatFenceLease;
use App\Presentation\Telegram\Inbox\TelegramUpdateFailureClass;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaim;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxClaimStatus;
use App\Presentation\Telegram\Inbox\TelegramUpdateInboxStoreInterface;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

readonly class TelegramUpdateProcessor
{
    public function __construct(
        private TelegramUpdateRouter $updateRouter,
        private TelegramUpdateInboxStoreInterface $inboxStore,
        private TelegramApiClientInterface $telegramClient,
        private TelegramChatFenceCoordinatorInterface $chatFenceCoordinator,
        private LoggerInterface $logger,
        private int $maxAttempts,
    ) {
        if ($this->maxAttempts < 1) {
            throw new InvalidArgumentException('Telegram update failure attempt limit must be positive.');
        }
    }

    public function process(TelegramUpdate $update): TelegramUpdateProcessingResult
    {
        if ($update->updateId < 1) {
            throw new InvalidArgumentException('Telegram update must have a positive update_id.');
        }

        return $this->processClaimed($update->updateId, $update, null);
    }

    /** @param array<string, mixed> $payload */
    public function processPayload(array $payload): TelegramUpdateProcessingResult
    {
        $updateId = $this->extractUpdateId($payload['update_id'] ?? null);
        if ($updateId === null) {
            throw new InvalidArgumentException('Telegram update must have a positive update_id.');
        }

        return $this->processClaimed($updateId, null, $payload);
    }

    /** @param array<string, mixed>|null $payload */
    private function processClaimed(int $updateId, ?TelegramUpdate $update, ?array $payload): TelegramUpdateProcessingResult
    {
        $claimResult = $this->inboxStore->claim($updateId);
        if ($claimResult->status === TelegramUpdateInboxClaimStatus::PROCESSED) {
            return TelegramUpdateProcessingResult::DUPLICATE;
        }

        if ($claimResult->status === TelegramUpdateInboxClaimStatus::QUARANTINED) {
            return TelegramUpdateProcessingResult::QUARANTINED;
        }

        if ($claimResult->status === TelegramUpdateInboxClaimStatus::IN_PROGRESS) {
            return TelegramUpdateProcessingResult::IN_PROGRESS;
        }

        $claim = $claimResult->claim
            ?? throw new LogicException('A claimed Telegram update must include its claim token.');

        $fenceLease = null;
        $claimReleasedForRetry = false;
        try {
            try {
                $update ??= $this->parsePayload($payload ?? [], $updateId);
            } catch (Throwable) {
                return $this->recordFailure($claim, TelegramUpdateFailureClass::MALFORMED_UPDATE);
            }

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
            } catch (Throwable $exception) {
                if (TelegramChatFenceFailureDetector::contains($exception)) {
                    return TelegramUpdateProcessingResult::IN_PROGRESS;
                }

                return $this->recordFailure($claim, TelegramUpdateFailureClass::PROCESSING_ERROR);
            }

            if (!$this->inboxStore->markProcessed($claim)) {
                return TelegramUpdateProcessingResult::IN_PROGRESS;
            }

            return TelegramUpdateProcessingResult::PROCESSED;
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

    private function recordFailure(
        TelegramUpdateInboxClaim $claim,
        TelegramUpdateFailureClass $failureClass,
    ): TelegramUpdateProcessingResult {
        $failure = $this->inboxStore->recordFailure($claim, $failureClass, $this->maxAttempts);
        if (!$failure->quarantined) {
            return TelegramUpdateProcessingResult::RETRYABLE_FAILURE;
        }

        $this->logger->error('Telegram update quarantined after repeated processing failures', [
            'update_id' => $claim->updateId,
            'failure_class' => $failureClass->value,
            'attempt_count' => $failure->attemptCount,
        ]);

        return TelegramUpdateProcessingResult::QUARANTINED;
    }

    /** @param array<string, mixed> $payload */
    private function parsePayload(array $payload, int $updateId): TelegramUpdate
    {
        foreach (['message', 'channel_post', 'callback_query'] as $field) {
            if (array_key_exists($field, $payload) && $payload[$field] !== null && !is_array($payload[$field])) {
                throw new InvalidArgumentException('Telegram update field has an invalid shape.');
            }
        }

        $update = TelegramUpdate::fromArray($payload);
        if ($update->updateId !== $updateId) {
            throw new InvalidArgumentException('Telegram update identifier changed during parsing.');
        }

        return $update;
    }

    private function extractUpdateId(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $updateId = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($updateId) && $updateId > 0 ? $updateId : null;
    }
}
