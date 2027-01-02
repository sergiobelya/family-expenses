<?php

namespace App\Tests\Unit\Presentation\Telegram\Controller;

use App\Presentation\Telegram\Controller\TelegramWebhookController;
use App\Presentation\Telegram\TelegramUpdateProcessor;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class TelegramWebhookControllerTest extends TestCase
{
    public function testRejectsInvalidSecretToken(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->never())->method('processPayload');
        $controller = new TelegramWebhookController($processor, new NullLogger(), 'expected_secret');

        $response = $controller($this->createRequest('wrong_secret'));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testRejectsRequestWhenConfiguredSecretIsMissing(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->never())->method('processPayload');
        $controller = new TelegramWebhookController($processor, new NullLogger(), null);

        $response = $controller($this->createRequest('my_secret'));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testRejectsRequestWhenConfiguredSecretIsEmpty(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->never())->method('processPayload');
        $controller = new TelegramWebhookController($processor, new NullLogger(), '');

        $response = $controller($this->createRequest('my_secret'));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testRejectsRequestWithoutToken(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->never())->method('processPayload');
        $controller = new TelegramWebhookController($processor, new NullLogger(), 'my_secret');

        $response = $controller($this->createRequest(null));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testRejectsRequestWithEmptyToken(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->never())->method('processPayload');
        $controller = new TelegramWebhookController($processor, new NullLogger(), 'my_secret');

        $response = $controller($this->createRequest(''));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testDoesNotLogConfiguredOrReceivedSecret(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->never())->method('processPayload');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with('Rejected Telegram webhook update: invalid secret token', []);

        $controller = new TelegramWebhookController($processor, $logger, 'configured-secret');

        $response = $controller($this->createRequest('received-secret'));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testAcceptsValidSecretAndProcessesUpdate(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->once())
            ->method('processPayload')
            ->willReturn(TelegramUpdateProcessingResult::PROCESSED);

        $controller = new TelegramWebhookController($processor, new NullLogger(), 'my_secret');

        $payload = json_encode([
            'update_id' => 123,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 111],
                'from' => ['id' => 222],
                'text' => '/start',
            ],
        ], JSON_THROW_ON_ERROR);

        $request = new Request([], [], [], [], [], [
            'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => 'my_secret',
        ], $payload);

        $response = $controller($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testSkipsDuplicateUpdate(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->once())
            ->method('processPayload')
            ->willReturn(TelegramUpdateProcessingResult::DUPLICATE);

        $controller = new TelegramWebhookController($processor, new NullLogger(), 'my_secret');

        $request = $this->createRequest('my_secret', ['update_id' => 123]);
        $response = $controller($request);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $content = $response->getContent();
        self::assertNotFalse($content);
        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($data['duplicate'] ?? false);
    }

    public function testRetriesWebhookDeliveryWhenAnUpdateIsAlreadyBeingProcessed(): void
    {
        $processor = $this->createMock(TelegramUpdateProcessor::class);
        $processor->expects($this->once())
            ->method('processPayload')
            ->willReturn(TelegramUpdateProcessingResult::IN_PROGRESS);

        $controller = new TelegramWebhookController($processor, new NullLogger(), 'my_secret');

        $response = $controller($this->createRequest('my_secret', ['update_id' => 123]));

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame('1', $response->headers->get('Retry-After'));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createRequest(?string $secretToken, array $payload = ['update_id' => 1]): Request
    {
        $headers = $secretToken === null ? [] : ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $secretToken];

        return new Request([], [], [], [], [], $headers, json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
