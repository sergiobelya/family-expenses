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

        return $this->processClaimed($update->updateId, $update, $update->raw === [] ? null : $update->raw);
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

    public function replayQuarantined(int $updateId): ?TelegramUpdateProcessingResult
    {
        $replay = $this->inboxStore->claimQuarantinedForReplay($updateId);
        if ($replay === null) {
            return null;
        }

        return $this->processClaimed($updateId, null, $replay->payload, $replay->claim);
    }

    /** @param array<string, mixed>|null $payload */
    private function processClaimed(
        int $updateId,
        ?TelegramUpdate $update,
        ?array $payload,
        ?TelegramUpdateInboxClaim $preclaimed = null,
    ): TelegramUpdateProcessingResult {
        $claim = $preclaimed;
        if ($claim === null) {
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
        }

        $fenceLease = null;
        $claimReleasedForRetry = false;
        try {
            try {
                $update ??= $this->parsePayload($payload ?? [], $updateId);
            } catch (Throwable) {
                return $this->recordFailure($claim, TelegramUpdateFailureClass::MALFORMED_UPDATE, $payload);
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

                return $this->recordFailure($claim, TelegramUpdateFailureClass::PROCESSING_ERROR, $payload);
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

    /** @param array<string, mixed>|null $payload */
    private function recordFailure(
        TelegramUpdateInboxClaim $claim,
        TelegramUpdateFailureClass $failureClass,
        ?array $payload,
    ): TelegramUpdateProcessingResult {
        $failure = $this->inboxStore->recordFailure(
            $claim,
            $failureClass,
            $this->maxAttempts,
            $payload === null ? null : $this->minimalReplayPayload($payload),
        );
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

    /** @param array<string, mixed> $payload
     *  @return array<string, mixed>
     */
    private function minimalReplayPayload(array $payload): array
    {
        $minimal = array_intersect_key($payload, ['update_id' => true]);
        foreach (['message', 'channel_post'] as $field) {
            if (array_key_exists($field, $payload)) {
                $message = $this->minimalMessage($payload[$field]);
                if ($message !== null) {
                    $minimal[$field] = $message;
                }
            }
        }

        if (array_key_exists('callback_query', $payload)) {
            $callback = $this->retainKeys($payload['callback_query'], ['id', 'data', 'from', 'message']);
            if (is_array($callback)) {
                if (array_key_exists('from', $callback)) {
                    $callback['from'] = $this->retainKeys(
                        $callback['from'],
                        ['id', 'username', 'first_name', 'last_name', 'language_code'],
                    );
                }
                if (array_key_exists('message', $callback)) {
                    $callback['message'] = $this->retainMessageForCallback($callback['message']);
                }
            }
            if (is_array($callback)) {
                $minimal['callback_query'] = $callback;
            }
        }

        return $minimal;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function minimalMessage(mixed $message): ?array
    {
        $minimal = $this->retainKeys($message, ['message_id', 'text', 'chat', 'from']);
        if (is_array($minimal)) {
            if (array_key_exists('chat', $minimal)) {
                $minimal['chat'] = $this->retainKeys($minimal['chat'], ['id', 'type']);
            }
            if (array_key_exists('from', $minimal)) {
                $minimal['from'] = $this->retainKeys(
                    $minimal['from'],
                    ['id', 'username', 'first_name', 'last_name', 'language_code'],
                );
            }
        }

        return $minimal;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function retainMessageForCallback(mixed $message): ?array
    {
        $minimal = $this->retainKeys($message, ['message_id', 'chat']);
        if (is_array($minimal) && array_key_exists('chat', $minimal)) {
            $minimal['chat'] = $this->retainKeys($minimal['chat'], ['id', 'type']);
        }

        return $minimal;
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed>|null
     */
    private function retainKeys(mixed $value, array $keys): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        return array_intersect_key($value, array_fill_keys($keys, true));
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
