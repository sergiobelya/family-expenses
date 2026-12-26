<?php

namespace App\Tests\Unit\Presentation\Telegram\Console;

use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use LogicException;
use Throwable;

final class FakeTelegramApiClient implements TelegramApiClientInterface
{
    /** @var list<?int> */
    public array $requestedOffsets = [];

    /**
     * @param list<list<array<string, mixed>>|Throwable> $responses
     */
    public function __construct(private array $responses) {}

    /**
     * @return list<array<string, mixed>>
     */
    #[\Override]
    public function getUpdates(?int $offset, int $timeout = 30): array
    {
        $this->requestedOffsets[] = $offset;
        $response = array_shift($this->responses);
        if ($response instanceof Throwable) {
            throw $response;
        }

        $updates = $response ?? [];

        if ($offset === null) {
            return $updates;
        }

        return array_values(array_filter(
            $updates,
            static fn(array $update): bool => (int) ($update['update_id'] ?? 0) >= $offset,
        ));
    }

    #[\Override]
    public function sendMessage(
        int|string $chatId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML',
        bool $disableNotification = false,
    ): array {
        throw new LogicException('Message sending is not used by polling tests.');
    }

    #[\Override]
    public function sendDocument(
        int|string $chatId,
        string $filename,
        string $contents,
        string $contentType = 'text/csv; charset=utf-8',
    ): array {
        throw new LogicException('Document sending is not used by polling tests.');
    }

    #[\Override]
    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML',
    ): array {
        throw new LogicException('Message editing is not used by polling tests.');
    }

    #[\Override]
    public function editMessageOrReplace(
        int|string $chatId,
        int $messageId,
        string $text,
        array $replyMarkup,
        string $replacedCardText,
        bool $deletePreviousOnFailure = false,
    ): int {
        throw new LogicException('Message editing is not used by polling tests.');
    }

    #[\Override]
    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): bool
    {
        throw new LogicException('Callback responses are not used by polling tests.');
    }

    #[\Override]
    public function deleteMessage(int|string $chatId, int $messageId): bool
    {
        throw new LogicException('Message deletion is not used by polling tests.');
    }
}
