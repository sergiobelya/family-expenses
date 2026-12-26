<?php

namespace App\Presentation\Telegram\Client;

interface TelegramApiClientInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function getUpdates(?int $offset, int $timeout = 30): array;

    /**
     * @param array<string, mixed>|null $replyMarkup
     * @return array<string, mixed>
     */
    public function sendMessage(
        int|string $chatId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML',
        bool $disableNotification = false,
    ): array;

    /** @return array<string, mixed> */
    public function sendDocument(
        int|string $chatId,
        string $filename,
        string $contents,
        string $contentType = 'text/csv; charset=utf-8',
    ): array;

    /**
     * @param array<string, mixed>|null $replyMarkup
     * @return array<string, mixed>
     */
    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML',
    ): array;

    /**
     * Edits a card or sends a replacement when Telegram no longer allows the edit.
     *
     * @param array<string, mixed> $replyMarkup
     */
    public function editMessageOrReplace(
        int|string $chatId,
        int $messageId,
        string $text,
        array $replyMarkup,
        string $replacedCardText,
        bool $deletePreviousOnFailure = false,
    ): int;

    public function answerCallbackQuery(
        string $callbackQueryId,
        ?string $text = null,
        bool $showAlert = false,
    ): bool;

    public function deleteMessage(int|string $chatId, int $messageId): bool;
}
