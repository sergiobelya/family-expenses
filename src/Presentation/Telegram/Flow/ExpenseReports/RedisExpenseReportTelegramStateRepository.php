<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use Psr\Cache\CacheItemPoolInterface;
use Throwable;

final readonly class RedisExpenseReportTelegramStateRepository
{
    private const int TTL_SECONDS = 86400;

    public function __construct(private CacheItemPoolInterface $cache) {}

    public function save(ExpenseReportTelegramState $state): void
    {
        $item = $this->cache->getItem($this->key($state));
        $item->set(json_encode([
            'report_id' => (string) $state->reportId,
            'family_id' => (string) $state->familyId,
            'user_id' => (string) $state->userId,
            'telegram_user_id' => $state->telegramUserId,
            'chat_id' => $state->chatId,
            'language' => $state->language,
            'family_name' => $state->familyName,
            'progress_message_id' => $state->progressMessageId,
            'revision' => $state->revision,
        ], JSON_THROW_ON_ERROR));
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);
    }

    public function find(string $reportId, string $userId): ?ExpenseReportTelegramState
    {
        $item = $this->cache->getItem($this->keyFor($reportId, $userId));
        if (!$item->isHit() || !is_string($item->get())) {
            return null;
        }
        $payload = json_decode($item->get(), true);
        if (!is_array($payload)) {
            return null;
        }

        $fields = [
            'report_id', 'family_id', 'user_id', 'telegram_user_id', 'chat_id', 'language',
            'family_name', 'progress_message_id', 'revision',
        ];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $payload)) {
                return null;
            }
        }
        $reportId = $payload['report_id'] ?? null;
        $familyId = $payload['family_id'] ?? null;
        $userId = $payload['user_id'] ?? null;
        $telegramUserId = $payload['telegram_user_id'] ?? null;
        $chatId = $payload['chat_id'] ?? null;
        $language = $payload['language'] ?? null;
        $familyName = $payload['family_name'] ?? null;
        $progressMessageId = $payload['progress_message_id'] ?? null;
        $revision = $payload['revision'] ?? null;
        if (
            !is_string($reportId)
            || !is_string($familyId)
            || !is_string($userId)
            || !is_int($telegramUserId)
            || !is_int($chatId)
            || !is_string($language)
            || !is_string($familyName)
            || ($progressMessageId !== null && !is_int($progressMessageId))
            || !is_int($revision)
        ) {
            return null;
        }

        try {
            return new ExpenseReportTelegramState(
                ExpenseReportId::fromString($reportId),
                FamilyId::fromString($familyId),
                UserId::fromString($userId),
                $telegramUserId,
                $chatId,
                $language,
                $familyName,
                $progressMessageId,
                $revision,
            );
        } catch (Throwable) {
            return null;
        }
    }

    public function delete(string $reportId, string $userId): void
    {
        $this->cache->deleteItem($this->keyFor($reportId, $userId));
    }

    private function key(ExpenseReportTelegramState $state): string
    {
        return $this->keyFor((string) $state->reportId, (string) $state->userId);
    }

    private function keyFor(string $reportId, string $userId): string
    {
        return 'telegram.expense-report.' . UserId::fromString($userId) . '.' . ExpenseReportId::fromString($reportId);
    }
}
