<?php

namespace App\Presentation\Telegram\Client;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

readonly class TelegramApiClient implements TelegramApiClientInterface
{
    private string $botToken;
    private HttpClientInterface $httpClient;
    private TelegramBotTokenRedactor $tokenRedactor;
    private LoggerInterface $logger;

    public function __construct(
        string $botToken,
        HttpClientInterface $httpClient,
        TelegramBotTokenRedactor $tokenRedactor,
        ?LoggerInterface $logger = null,
    ) {
        $this->botToken = $botToken;
        $this->httpClient = $httpClient;
        $this->tokenRedactor = $tokenRedactor;
        $this->logger = $logger ?? new NullLogger();
    }

    #[\Override]
    public function sendMessage(
        int|string $chatId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML',
        bool $disableNotification = false,
    ): array {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        if ($disableNotification) {
            $payload['disable_notification'] = true;
        }

        return $this->request('sendMessage', $payload);
    }

    #[\Override]
    public function sendDocument(
        int|string $chatId,
        string $filename,
        string $contents,
        string $contentType = 'text/csv; charset=utf-8',
    ): array {
        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}\z/', $filename) !== 1) {
            throw new InvalidArgumentException('Telegram document filename is invalid.');
        }
        if (!in_array($contentType, [
            'application/octet-stream',
            'text/csv; charset=utf-8',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ], true)) {
            throw new InvalidArgumentException('Telegram document content type is invalid.');
        }

        $boundary = 'telegram-' . bin2hex(random_bytes(16));
        $body = '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="chat_id"' . "\r\n\r\n"
            . $chatId . "\r\n"
            . '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="document"; filename="' . $filename . '"' . "\r\n"
            . 'Content-Type: ' . $contentType . "\r\n\r\n"
            . $contents . "\r\n"
            . '--' . $boundary . "--\r\n";

        return $this->requestWithOptions('sendDocument', [
            'body' => $body,
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
        ]);
    }

    #[\Override]
    public function getUpdates(?int $offset, int $timeout = 30): array
    {
        $payload = ['timeout' => $timeout];
        if ($offset !== null) {
            $payload['offset'] = $offset;
        }

        $response = $this->request('getUpdates', $payload, $timeout + 5);
        if (!($response['ok'] ?? false) || !is_array($response['result'] ?? null)) {
            throw new RuntimeException(sprintf(
                'Telegram getUpdates failed: %s',
                $response['description'] ?? 'invalid API response',
            ));
        }

        $updates = $response['result'];
        if (!array_is_list($updates)) {
            throw new RuntimeException('Telegram getUpdates returned a non-list result.');
        }

        $normalizedUpdates = [];
        foreach ($updates as $update) {
            if (!is_array($update)) {
                throw new RuntimeException('Telegram getUpdates returned an invalid update.');
            }

            /** @var array<string, mixed> $update */
            $normalizedUpdates[] = $update;
        }

        return $normalizedUpdates;
    }

    #[\Override]
    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML',
    ): array {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => $parseMode,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        return $this->request('editMessageText', $payload);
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
        try {
            $response = $this->editMessageText($chatId, $messageId, $text, $replyMarkup);
        } catch (Throwable $exception) {
            $response = ['ok' => false, 'description' => $this->tokenRedactor->redact($exception->getMessage())];
        }

        if (
            $this->isSuccessful($response)
            || $this->isMessageNotModified((string) ($response['description'] ?? ''))
        ) {
            return $messageId;
        }

        return $this->sendReplacementMessage(
            $chatId,
            $messageId,
            $text,
            $replyMarkup,
            $replacedCardText,
            $deletePreviousOnFailure,
        );
    }

    #[\Override]
    public function answerCallbackQuery(
        string $callbackQueryId,
        ?string $text = null,
        bool $showAlert = false,
    ): bool {
        $payload = [
            'callback_query_id' => $callbackQueryId,
            'show_alert' => $showAlert,
        ];

        if ($text !== null) {
            $payload['text'] = $text;
        }

        $response = $this->request('answerCallbackQuery', $payload);

        return (bool) ($response['result'] ?? false);
    }

    #[\Override]
    public function deleteMessage(int|string $chatId, int $messageId): bool
    {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
        ];

        $response = $this->request('deleteMessage', $payload);

        return (bool) ($response['result'] ?? false);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function request(string $method, array $payload, int $timeout = 10): array
    {
        return $this->requestWithOptions($method, ['json' => $payload], $timeout);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function requestWithOptions(string $method, array $options, int $timeout = 10): array
    {
        $url = sprintf('https://api.telegram.org/bot%s/%s', $this->botToken, $method);

        try {
            $options['timeout'] = $timeout;
            $response = $this->httpClient->request('POST', $url, $options);

            $statusCode = $response->getStatusCode();
            $data = $this->tokenRedactor->redactArray($response->toArray(false));

            if ($statusCode >= 400 || !($data['ok'] ?? false)) {
                $this->logger->warning('Telegram API error response', [
                    'method' => $method,
                    'status_code' => $statusCode,
                    'response' => $data,
                ]);
            }

            return $data;
        } catch (Throwable $e) {
            $this->logger->error('Failed to execute Telegram API request', [
                'method' => $method,
                'error' => $this->tokenRedactor->redact($e->getMessage()),
            ]);

            return ['ok' => false, 'description' => 'Telegram API request failed.'];
        }
    }

    /**
     * @param array<string, mixed> $response
     */
    private function isSuccessful(array $response): bool
    {
        return ($response['ok'] ?? false) === true;
    }

    private function isMessageNotModified(string $description): bool
    {
        return str_contains(strtolower($description), 'message is not modified');
    }

    /**
     * @param array<string, mixed> $replyMarkup
     */
    private function sendReplacementMessage(
        int|string $chatId,
        int $previousMessageId,
        string $text,
        array $replyMarkup,
        string $replacedCardText,
        bool $deletePreviousOnFailure,
    ): int {
        $response = $this->sendMessage($chatId, $text, $replyMarkup);
        if (!$this->isSuccessful($response)) {
            throw new RuntimeException(sprintf(
                'Unable to send replacement Telegram message: %s',
                $response['description'] ?? 'unknown Telegram API error',
            ));
        }

        $replacementMessageId = $this->sentMessageId($response);
        if ($replacementMessageId !== $previousMessageId) {
            $this->cleanupReplacedMessage(
                $chatId,
                $previousMessageId,
                $replacedCardText,
                $deletePreviousOnFailure,
            );
        }

        return $replacementMessageId;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function sentMessageId(array $response): int
    {
        $messageId = $response['result']['message_id'] ?? null;
        if (is_int($messageId) && $messageId > 0) {
            return $messageId;
        }
        if (is_string($messageId) && ctype_digit($messageId) && (int) $messageId > 0) {
            return (int) $messageId;
        }

        throw new RuntimeException('Telegram did not return the sent replacement message ID.');
    }

    private function cleanupReplacedMessage(
        int|string $chatId,
        int $messageId,
        string $replacementText,
        bool $deletePreviousOnFailure,
    ): void {
        if ($deletePreviousOnFailure && $this->deleteMessage($chatId, $messageId)) {
            return;
        }

        try {
            $this->closeReplacedMessage($chatId, $messageId, $replacementText);
        } catch (Throwable $exception) {
            $this->logger->warning('Unable to close replaced Telegram message', [
                'message_id' => $messageId,
                'error' => $this->tokenRedactor->redact($exception->getMessage()),
            ]);
        }
    }

    private function closeReplacedMessage(int|string $chatId, int $messageId, string $replacementText): void
    {
        $response = $this->editMessageText(
            $chatId,
            $messageId,
            $replacementText,
            ['inline_keyboard' => []],
        );
        if (
            !$this->isSuccessful($response)
            && !$this->isMessageNotModified((string) ($response['description'] ?? ''))
        ) {
            $this->logger->warning('Unable to close replaced Telegram message', [
                'message_id' => $messageId,
                'description' => $this->tokenRedactor->redact(
                    (string) ($response['description'] ?? 'unknown Telegram API error'),
                ),
            ]);
        }
    }
}
