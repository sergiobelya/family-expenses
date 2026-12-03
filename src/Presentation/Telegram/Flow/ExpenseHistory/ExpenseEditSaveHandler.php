<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\Command\EditExpenseCommand;
use App\Expense\Domain\Exception\CategoryNotFoundException;
use App\Expense\Domain\Exception\ExpenseNotAuthorException;
use App\Expense\Domain\Exception\ExpenseNotFoundException;
use App\Expense\Domain\Exception\StoreNotFoundException;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\DateParser;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

final readonly class ExpenseEditSaveHandler
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBus,
        private ExpenseEditSessionPresenter $sessionPresenter,
        private ExpenseEditSessionValidator $sessionValidator,
        private DateParser $dateParser,
        private MapExceptionToTranslatableMessage $exceptionToMessage,
        private LoggerInterface $logger,
        private TranslatorInterface $translator,
    ) {}

    public function save(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
    ): void {
        if ($session->view !== ExpenseEditView::REVIEW) {
            $this->answer($update, $context, 'expense.history.edit.stale', true);
            return;
        }
        if (!$this->sessionValidator->isReadyToSave($session)) {
            $this->answer($update, $context, 'expense.history.edit.allocation_mismatch', true);
            $this->sessionPresenter->render($context, $state, $session->transition(ExpenseEditView::CATEGORIES, searchQuery: null));
            return;
        }
        $dateResult = $this->dateParser->parse(
            $session->purchaseDate->setTimezone($context->activeFamily->getTimezone()->toDateTimeZone())->format('Y-m-d'),
            $context->activeFamily->getTimezone()->toDateTimeZone(),
        );
        if (isset($dateResult['error'])) {
            $key = 'expense.add.' . $dateResult['error'];
            $this->answer($update, $context, $key, true);
            $this->sessionPresenter->render($context, $state, $session, error: $this->trans($context, $key));
            return;
        }
        $allocations = [];
        foreach ($session->allocations as $allocation) {
            if ($allocation->categoryId === null || $allocation->amount === null) {
                $this->answer($update, $context, 'expense.history.edit.allocation_mismatch', true);
                return;
            }
            $allocations[] = new AllocationItem($allocation->categoryId, $allocation->amount);
        }
        try {
            $this->messageBus->dispatchCommand(new EditExpenseCommand(
                expenseId: $session->expenseId,
                familyId: $context->activeFamily->getId(),
                userId: $context->user->getId(),
                storeId: $session->storeId,
                amount: $session->amount,
                currency: $session->currency,
                allocations: $allocations,
                purchaseDate: $dateResult['date'],
            ));
        } catch (ExpenseNotFoundException|ExpenseNotAuthorException|NotFamilyMemberException) {
            $this->answer($update, $context, 'expense.history.edit.access_lost', true);
            $this->sessionPresenter->returnToHistory($context, $state, 'expense.history.unavailable');
            return;
        } catch (StoreNotFoundException|CategoryNotFoundException $exception) {
            $error = $this->exceptionText($exception, $context);
            $this->answer($update, $context, $error, true);
            $this->sessionPresenter->render($context, $state, $session, error: $error);
            return;
        } catch (Throwable $exception) {
            $this->logger->error('Failed to save edited expense.', [
                'expenseId' => (string) $session->expenseId,
                'familyId' => (string) $context->activeFamily->getId(),
                'userId' => (string) $context->user->getId(),
                'exception' => $exception,
            ]);
            $error = $this->exceptionText($exception, $context);
            $this->answer($update, $context, 'expense.history.edit.save_failed', true);
            $this->sessionPresenter->render($context, $state, $session, error: $error);
            return;
        }
        $this->answer($update, $context, 'expense.history.edit.updated');
        $this->sessionPresenter->returnToDetails($context, $state, 'expense.history.edit.updated');
    }

    private function answer(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        string $key,
        bool $showAlert = false,
    ): void {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery(
                $update->callbackQueryId,
                $this->trans($context, $key),
                $showAlert,
            );
        }
    }

    private function exceptionText(Throwable $exception, TelegramFamilyMemberContext $context): string
    {
        return $this->exceptionToMessage->__invoke($exception)->trans($this->translator, $context->language);
    }

    private function trans(TelegramFamilyMemberContext $context, string $key): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
