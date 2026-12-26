<?php

namespace App\Tests\Unit\Presentation\Telegram\Client;

use App\Presentation\Telegram\Client\TelegramApiClient;
use App\Presentation\Telegram\Client\TelegramBotTokenRedactor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(TelegramApiClient::class)]
final class TelegramApiClientTest extends TestCase
{
    public function testSendDocumentUsesMultipartFormData(): void
    {
        $request = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$request): MockResponse {
            $request = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('{"ok":true,"result":{"message_id":72}}');
        });
        $client = new TelegramApiClient('test-token', $httpClient, new TelegramBotTokenRedactor('test-token'));

        $response = $client->sendDocument(111, 'expense-report-2026-03.csv', "Report\r\nAmount,PLN\r\n12.34,PLN\r\n");

        self::assertTrue($response['ok']);
        self::assertIsArray($request);
        self::assertSame('POST', $request['method']);
        self::assertStringEndsWith('/sendDocument', $request['url']);
        $contentType = $request['options']['normalized_headers']['content-type'][0] ?? '';
        self::assertStringStartsWith('Content-Type: multipart/form-data; boundary=', $contentType);
        self::assertStringContainsString('name="chat_id"', $request['options']['body']);
        self::assertStringContainsString('111', $request['options']['body']);
        self::assertStringContainsString('filename="expense-report-2026-03.csv"', $request['options']['body']);
        self::assertStringContainsString("12.34,PLN\r\n", $request['options']['body']);
        self::assertStringContainsString('Content-Type: text/csv; charset=utf-8', $request['options']['body']);
    }

    public function testSendXlsxDocumentUsesSpreadsheetMimeType(): void
    {
        $request = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$request): MockResponse {
            $request = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('{"ok":true}');
        });
        $client = new TelegramApiClient('test-token', $httpClient, new TelegramBotTokenRedactor('test-token'));

        $client->sendDocument(
            111,
            'expense-report-2026-03.xlsx',
            'xlsx-bytes',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );

        self::assertIsArray($request);
        self::assertStringContainsString(
            'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $request['options']['body'],
        );
    }

    public function testSendDocumentRejectsUntrustedContentType(): void
    {
        $client = new TelegramApiClient(
            'test-token',
            new MockHttpClient(static fn(): MockResponse => new MockResponse('{"ok":true}')),
            new TelegramBotTokenRedactor('test-token'),
        );

        $this->expectException(\InvalidArgumentException::class);

        $client->sendDocument(111, 'report.xlsx', 'content', "text/plain\r\nX-Injected: yes");
    }

    public function testSendDocumentRejectsUnsafeFilename(): void
    {
        $client = new TelegramApiClient(
            'test-token',
            new MockHttpClient(static fn(): MockResponse => new MockResponse('{"ok":true}')),
            new TelegramBotTokenRedactor('test-token'),
        );

        $this->expectException(\InvalidArgumentException::class);

        $client->sendDocument(111, '../report.csv', 'content');
    }

    public function testSendMessageCanDisableNotifications(): void
    {
        $requests = [];
        $client = $this->createClient([
            $this->response(['ok' => true, 'result' => ['message_id' => 51]]),
        ], $requests);

        $client->sendMessage(111, 'Refresh keyboard', disableNotification: true);

        self::assertSame(true, $requests[0]['payload']['disable_notification']);
    }

    public function testSuccessfulEditReturnsTheExistingMessageId(): void
    {
        $requests = [];
        $client = $this->createClient([
            $this->response(['ok' => true, 'result' => ['message_id' => 51]]),
        ], $requests);

        self::assertSame(51, $client->editMessageOrReplace(111, 51, 'Updated', [], 'Moved'));
        self::assertCount(1, $requests);
    }

    public function testUnchangedEditDoesNotSendAReplacement(): void
    {
        $requests = [];
        $client = $this->createClient([
            $this->response([
                'ok' => false,
                'description' => 'Bad Request: message is not modified',
            ], 400),
        ], $requests);

        self::assertSame(51, $client->editMessageOrReplace(111, 51, 'Same', [], 'Moved'));
        self::assertCount(1, $requests);
    }

    public function testFailedEditSendsReplacementAndClosesPreviousCard(): void
    {
        $requests = [];
        $client = $this->createClient([
            $this->response(['ok' => false, 'description' => 'message cannot be edited'], 400),
            $this->response(['ok' => true, 'result' => ['message_id' => 99]]),
            $this->response(['ok' => true, 'result' => true]),
        ], $requests);

        self::assertSame(
            99,
            $client->editMessageOrReplace(
                111,
                51,
                'Updated',
                ['inline_keyboard' => []],
                'This card moved.',
            ),
        );
        self::assertSame([
            'editMessageText',
            'sendMessage',
            'editMessageText',
        ], array_column($requests, 'endpoint'));
        self::assertSame('This card moved.', $requests[2]['payload']['text']);
        self::assertSame(['inline_keyboard' => []], $requests[2]['payload']['reply_markup']);
    }

    public function testCatalogFallbackDeletesPreviousCardWhenPossible(): void
    {
        $requests = [];
        $client = $this->createClient([
            $this->response(['ok' => false, 'description' => 'message cannot be edited'], 400),
            $this->response(['ok' => true, 'result' => ['message_id' => 99]]),
            $this->response(['ok' => true, 'result' => true]),
        ], $requests);

        self::assertSame(
            99,
            $client->editMessageOrReplace(111, 51, 'Updated', [], 'Moved', deletePreviousOnFailure: true),
        );
        self::assertSame(['editMessageText', 'sendMessage', 'deleteMessage'], array_column($requests, 'endpoint'));
        self::assertSame(51, $requests[2]['payload']['message_id']);
    }

    public function testReplacementSendFailureIsReported(): void
    {
        $requests = [];
        $client = $this->createClient([
            $this->response(['ok' => false, 'description' => 'message cannot be edited'], 400),
            $this->response(['ok' => false, 'description' => 'chat not found'], 400),
        ], $requests);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to send replacement Telegram message');

        $client->editMessageOrReplace(111, 51, 'Updated', [], 'Moved');
    }

    public function testTransportFailureDoesNotExposeBotTokenInLogsOrResponse(): void
    {
        $botToken = '123456:sentinel-secret-token';
        $transportError = sprintf(
            'Operation timed out for "https://api.telegram.org/bot%s/sendMessage".',
            $botToken,
        );
        $httpClient = new MockHttpClient(static function () use ($transportError): never {
            throw new TransportException($transportError);
        });
        $handler = new TestHandler();
        $logger = new Logger('app', [$handler]);
        $client = new TelegramApiClient(
            $botToken,
            $httpClient,
            new TelegramBotTokenRedactor($botToken),
            $logger,
        );

        $response = $client->sendMessage(111, 'Hello');
        $logs = json_encode(
            array_map(static fn($record): array => $record->toArray(), $handler->getRecords()),
            JSON_THROW_ON_ERROR,
        );

        self::assertSame('Telegram API request failed.', $response['description']);
        self::assertStringNotContainsString($botToken, $response['description']);
        self::assertStringNotContainsString($botToken, $logs);
        self::assertStringContainsString('[REDACTED]', $logs);
    }

    public function testApiErrorResponseDoesNotExposeBotTokenInLogsOrResponse(): void
    {
        $botToken = '123456:sentinel-secret-token';
        $httpClient = new MockHttpClient(new MockResponse(
            json_encode([
                'ok' => false,
                'description' => sprintf('Unauthorized: %s', $botToken),
            ], JSON_THROW_ON_ERROR),
            ['http_code' => 401],
        ));
        $handler = new TestHandler();
        $logger = new Logger('app', [$handler]);
        $client = new TelegramApiClient(
            $botToken,
            $httpClient,
            new TelegramBotTokenRedactor($botToken),
            $logger,
        );

        $response = $client->sendMessage(111, 'Hello');
        $logs = json_encode(
            array_map(static fn($record): array => $record->toArray(), $handler->getRecords()),
            JSON_THROW_ON_ERROR,
        );

        self::assertStringNotContainsString($botToken, $response['description']);
        self::assertStringNotContainsString($botToken, $logs);
        self::assertStringContainsString('[REDACTED]', $response['description']);
    }

    /**
     * @param list<MockResponse> $responses
     * @param list<array{endpoint: string, payload: array<string, mixed>}> $requests
     */
    private function createClient(array $responses, array &$requests): TelegramApiClient
    {
        $httpClient = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$responses, &$requests): MockResponse {
                $body = $options['body'] ?? null;
                if (!is_string($body)) {
                    throw new RuntimeException('Telegram API request did not contain a JSON body.');
                }
                $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($payload)) {
                    throw new RuntimeException('Telegram API request body was not a JSON object.');
                }
                $endpointSeparator = strrpos($url, '/');
                if ($endpointSeparator === false) {
                    throw new RuntimeException('Telegram API request URL did not contain an endpoint.');
                }

                $requests[] = [
                    'endpoint' => substr($url, $endpointSeparator + 1),
                    'payload' => $payload,
                ];
                $response = array_shift($responses);
                if ($response === null) {
                    throw new RuntimeException('Unexpected Telegram API request.');
                }

                return $response;
            },
        );

        return new TelegramApiClient(
            'test-token',
            $httpClient,
            new TelegramBotTokenRedactor('test-token'),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function response(array $body, int $statusCode = 200): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $statusCode]);
    }
}
