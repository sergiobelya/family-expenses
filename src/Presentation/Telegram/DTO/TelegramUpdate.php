<?php

namespace App\Presentation\Telegram\DTO;

final readonly class TelegramUpdate
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public int $updateId,
        public ?int $chatId,
        public ?int $fromUserId,
        public ?string $fromUsername,
        public ?string $fromFirstName,
        public ?string $fromLastName,
        public ?string $languageCode,
        public ?int $messageId,
        public ?string $text,
        public ?string $callbackQueryId,
        public ?string $callbackData,
        public ?int $callbackMessageId,
        public array $raw = [],
        public ?string $chatType = null,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $updateId = (int) ($data['update_id'] ?? 0);
        $message = $data['message'] ?? $data['channel_post'] ?? null;
        $callbackQuery = $data['callback_query'] ?? null;

        $chatId = null;
        $chatType = null;
        $fromUserId = null;
        $fromUsername = null;
        $fromFirstName = null;
        $fromLastName = null;
        $languageCode = null;
        $messageId = null;
        $text = null;
        $callbackQueryId = null;
        $callbackData = null;
        $callbackMessageId = null;

        if (is_array($callbackQuery)) {
            $callbackQueryId = (string) ($callbackQuery['id'] ?? '');
            $callbackData = isset($callbackQuery['data']) ? (string) $callbackQuery['data'] : null;

            $from = $callbackQuery['from'] ?? null;
            if (is_array($from)) {
                $fromUserId = (int) ($from['id'] ?? 0);
                $fromUsername = $from['username'] ?? null;
                $fromFirstName = $from['first_name'] ?? null;
                $fromLastName = $from['last_name'] ?? null;
                $languageCode = $from['language_code'] ?? null;
            }

            $cbMessage = $callbackQuery['message'] ?? null;
            if (is_array($cbMessage)) {
                $callbackMessageId = (int) ($cbMessage['message_id'] ?? 0);
                $chat = $cbMessage['chat'] ?? null;
                if (is_array($chat)) {
                    $chatId = (int) ($chat['id'] ?? 0);
                    $chatType = is_string($chat['type'] ?? null) ? $chat['type'] : null;
                }
            }
        } elseif (is_array($message)) {
            $messageId = (int) ($message['message_id'] ?? 0);
            $text = isset($message['text']) ? (string) $message['text'] : null;

            $chat = $message['chat'] ?? null;
            if (is_array($chat)) {
                $chatId = (int) ($chat['id'] ?? 0);
                $chatType = is_string($chat['type'] ?? null) ? $chat['type'] : null;
            }

            $from = $message['from'] ?? null;
            if (is_array($from)) {
                $fromUserId = (int) ($from['id'] ?? 0);
                $fromUsername = $from['username'] ?? null;
                $fromFirstName = $from['first_name'] ?? null;
                $fromLastName = $from['last_name'] ?? null;
                $languageCode = $from['language_code'] ?? null;
            }
        }

        return new self(
            updateId: $updateId,
            chatId: $chatId,
            chatType: $chatType,
            fromUserId: $fromUserId,
            fromUsername: $fromUsername,
            fromFirstName: $fromFirstName,
            fromLastName: $fromLastName,
            languageCode: $languageCode,
            messageId: $messageId,
            text: $text,
            callbackQueryId: $callbackQueryId,
            callbackData: $callbackData,
            callbackMessageId: $callbackMessageId,
            raw: $data,
        );
    }

    /**
     * @phpstan-assert-if-true string $this->callbackQueryId
     */
    public function isCallbackQuery(): bool
    {
        return $this->callbackQueryId !== null;
    }

    public function isMessage(): bool
    {
        return $this->messageId !== null;
    }

    public function isPrivateChat(): bool
    {
        return $this->chatType === 'private';
    }

    public function displayName(): ?string
    {
        $parts = array_map(
            static fn(?string $name): string => trim($name ?? ''),
            [$this->fromFirstName, $this->fromLastName],
        );
        $displayName = trim(implode(' ', array_filter($parts, static fn(string $name): bool => $name !== '')));

        return $displayName === '' ? null : $displayName;
    }

    public function withText(string $text): self
    {
        return new self(
            updateId: $this->updateId,
            chatId: $this->chatId,
            chatType: $this->chatType,
            fromUserId: $this->fromUserId,
            fromUsername: $this->fromUsername,
            fromFirstName: $this->fromFirstName,
            fromLastName: $this->fromLastName,
            languageCode: $this->languageCode,
            messageId: null,
            text: $text,
            callbackQueryId: null,
            callbackData: null,
            callbackMessageId: null,
            raw: $this->raw,
        );
    }
}
