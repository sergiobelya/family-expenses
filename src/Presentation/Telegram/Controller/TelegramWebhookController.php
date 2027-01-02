<?php

namespace App\Presentation\Telegram\Controller;

use App\Presentation\Telegram\TelegramUpdateProcessor;
use App\Presentation\Telegram\TelegramUpdateProcessingResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

#[Route('/webhook/telegram', name: 'telegram_webhook', methods: ['POST'])]
final readonly class TelegramWebhookController
{
    public function __construct(
        private TelegramUpdateProcessor $updateProcessor,
        private LoggerInterface $logger,
        #[Autowire('%app.telegram_webhook_secret%')]
        private ?string $expectedSecret = null,
    ) {}

    public function __invoke(Request $request): Response
    {
        $secretToken = $request->headers->get('X-Telegram-Bot-Api-Secret-Token');
        if (
            $this->expectedSecret === null
            || $this->expectedSecret === ''
            || $secretToken === null
            || $secretToken === ''
            || !hash_equals($this->expectedSecret, $secretToken)
        ) {
            $this->logger->warning('Rejected Telegram webhook update: invalid secret token', []);

            return new JsonResponse(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $content = $request->getContent();
        if (empty($content)) {
            return new JsonResponse(['error' => 'Empty body'], Response::HTTP_BAD_REQUEST);
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }

        $updateId = filter_var($data['update_id'] ?? null, FILTER_VALIDATE_INT);
        if ($updateId === false || $updateId < 1) {
            return new JsonResponse(['error' => 'Invalid update_id'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->updateProcessor->processPayload($data);
        } catch (Throwable $e) {
            $this->logger->error('Error processing Telegram update', [
                'update_id' => $updateId,
                'exception_class' => $e::class,
            ]);

            return new JsonResponse(
                ['error' => 'Update processing temporarily unavailable'],
                Response::HTTP_SERVICE_UNAVAILABLE,
                ['Retry-After' => '1'],
            );
        }

        if (
            $result === TelegramUpdateProcessingResult::IN_PROGRESS
            || $result === TelegramUpdateProcessingResult::RETRYABLE_FAILURE
        ) {
            return new JsonResponse(
                ['error' => 'Update is being retried'],
                Response::HTTP_SERVICE_UNAVAILABLE,
                ['Retry-After' => '1'],
            );
        }

        if ($result === TelegramUpdateProcessingResult::DUPLICATE) {
            $this->logger->info('Duplicate Telegram update ignored', ['update_id' => $updateId]);
            return new JsonResponse(['ok' => true, 'duplicate' => true]);
        }

        return new JsonResponse(['ok' => true]);
    }
}
