<?php

namespace App\Presentation\Telegram\Flow;

use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Context\TelegramUserContextResolver;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\MainMenuKeyboard;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

readonly class TelegramUpdateRouter
{
    /**
     * @param iterable<FlowHandlerInterface> $handlers
     */
    public function __construct(
        private TelegramUserContextResolver $contextResolver,
        private UserInteractionStateRepositoryInterface $stateRepository,
        private MainMenuKeyboard $mainMenuKeyboard,
        private TelegramApiClientInterface $telegramClient,
        private MapExceptionToTranslatableMessage $exceptionToTranslation,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[AutowireIterator('app.telegram_flow_handler')]
        private iterable $handlers,
    ) {}

    public function route(TelegramUpdate $update): void
    {
        $context = $this->contextResolver->resolve($update);
        if ($context === null) {
            return;
        }

        $fullMenuButtonText = $this->mainMenuKeyboard->textForFullMenuCallback(
            $update->callbackData,
            $context->language,
        );
        if ($fullMenuButtonText !== null) {
            if ($update->callbackQueryId !== null) {
                $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
            }
            $update = $update->withText($fullMenuButtonText);
        }

        $state = $this->stateRepository->get($context->telegramUserId);
        if ($this->isMainMenuNavigation($update, $context)) {
            $this->stateRepository->clear($context->telegramUserId);
            $state = null;
        }

        foreach ($this->handlers as $handler) {
            if ($handler instanceof FamilyContextFlowHandlerInterface) {
                if (!$context instanceof TelegramFamilyMemberContext) {
                    continue;
                }
                if (!$handler->supports($update, $context, $state)) {
                    continue;
                }
                try {
                    $handler->handle($update, $context, $state);
                } catch (Throwable $e) {
                    if (TelegramChatFenceFailureDetector::contains($e)) {
                        throw $e;
                    }
                    $this->handleUnhandledException($context, $e);
                }
                return;
            }

            if ($handler instanceof UserContextFlowHandlerInterface) {
                if (!$handler->supports($update, $context, $state)) {
                    continue;
                }
                try {
                    $handler->handle($update, $context, $state);
                } catch (Throwable $e) {
                    if (TelegramChatFenceFailureDetector::contains($e)) {
                        throw $e;
                    }
                    $this->handleUnhandledException($context, $e);
                }
                return;
            }

            throw new LogicException('Telegram flow handler must declare its context type.');
        }
    }

    private function handleUnhandledException(TelegramUserContext $context, Throwable $exception): void
    {
        $message = ($this->exceptionToTranslation)($exception);
        $messageForUser = $message->trans($this->translator, $context->language);
        $this->logger->error('Unhandled Telegram flow exception', [
            'user_id' => $context->telegramUserId,
            'translated_message' => $messageForUser,
            'exception' => $exception,
        ]);
        $this->telegramClient->sendMessage(chatId: $context->chatId, text: $messageForUser);
    }

    private function isMainMenuNavigation(TelegramUpdate $update, TelegramUserContext $context): bool
    {
        if ($update->callbackData === CallbackActions::NAV_MAIN_MENU) {
            return true;
        }

        if ($update->text === null) {
            return false;
        }

        return $this->mainMenuKeyboard->isMenuButton($update->text, $context->language)
            || in_array($update->text, ['/add', '/menu', '/start', '/settings', '/switch'], true);
    }
}
