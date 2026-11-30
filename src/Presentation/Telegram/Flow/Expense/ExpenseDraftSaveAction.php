<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\Command\FailExpenseSaveAttemptCommand;
use App\Expense\Application\Command\PrepareExpenseSaveAttemptCommand;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Exception\CategoryNotFoundException;
use App\Expense\Domain\Exception\StoreNotFoundException;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

final readonly class ExpenseDraftSaveAction
{
    public function __construct(
        private ExpenseDraftScreen $screen,
        private ExpenseSaveScreen $saveScreen,
        private ExpenseStorePickerScreen $storeScreen,
        private ExpenseAmountScreen $amountScreen,
        private ExpenseCategoryPickerScreen $categoryScreen,
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionRepository,
        private MessageBusDispatcherInterface $messageBus,
        private CoreExceptionMapper $exceptionMapper,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {}

    public function save(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $draft = $session->draft;
        $storeId = $draft->storeId;
        $amount = $draft->amount;
        $currency = $draft->currency;
        $purchaseDate = $draft->purchaseDate;
        if ($storeId === null || $amount === null || $currency === null || $purchaseDate === null || $draft->categoryAllocations === []) {
            $this->screen->renderReviewSummary($context, $session, $session->interaction->cardMessageId);
            return;
        }
        $this->persistSavingState($context, $session);
        $this->dispatchSave($context, $session, $storeId, $amount, $currency, $purchaseDate);
    }

    private function persistSavingState(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $session->draft->setStatus(ExpenseDraftStatus::SAVING);
        $this->draftService->saveDraft($session->draft, $context->user->getId(), $context->activeFamily->getId());
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $this->interactionRepository->saveInteractionState($session->draft, $session->interaction);
    }

    private function dispatchSave(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        StoreId $storeId,
        string $amount,
        string $currency,
        DateTimeImmutable $purchaseDate,
    ): void {
        $allocations = $this->allocationItems($session);
        $attemptPrepared = false;
        try {
            $this->prepareSaveAttempt($context, $session, $storeId, $amount, $currency, $purchaseDate, $allocations);
            $attemptPrepared = true;
            $this->dispatchAddExpense($context, $session, $storeId, $amount, $currency, $purchaseDate, $allocations);
            $session->draft->setStatus(ExpenseDraftStatus::SAVED);
            $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
        } catch (Throwable $exception) {
            $this->handleSaveFailure($context, $session, $attemptPrepared, $exception);
        }
    }

    /**
     * @return list<AllocationItem>
     */
    private function allocationItems(ExpenseDraftSession $session): array
    {
        return array_map(
            static fn(ExpenseAllocationData $item): AllocationItem => new AllocationItem($item->categoryId, $item->amount),
            $session->draft->categoryAllocations,
        );
    }

    /**
     * @param list<AllocationItem> $allocations
     */
    private function prepareSaveAttempt(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        StoreId $storeId,
        string $amount,
        string $currency,
        DateTimeImmutable $purchaseDate,
        array $allocations,
    ): void {
        $this->messageBus->dispatchCommand(new PrepareExpenseSaveAttemptCommand(
            familyId: $context->activeFamily->getId(),
            userId: $context->user->getId(),
            storeId: $storeId,
            amount: $amount,
            currency: $currency,
            allocations: $allocations,
            purchaseDate: $purchaseDate,
            idempotencyKey: $session->draft->idempotencyKey,
        ));
    }

    /**
     * @param list<AllocationItem> $allocations
     */
    private function dispatchAddExpense(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        StoreId $storeId,
        string $amount,
        string $currency,
        DateTimeImmutable $purchaseDate,
        array $allocations,
    ): void {
        $this->messageBus->dispatchCommand(new AddExpenseCommand(
            familyId: $context->activeFamily->getId(),
            userId: $context->user->getId(),
            storeId: $storeId,
            amount: $amount,
            currency: $currency,
            allocations: $allocations,
            purchaseDate: $purchaseDate,
            idempotencyKey: $session->draft->idempotencyKey,
        ));
    }

    private function handleSaveFailure(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        bool $attemptPrepared,
        Throwable $exception,
    ): void {
        if ($exception instanceof StoreNotFoundException) {
            $this->handleDefiniteRejection($context, $session, $attemptPrepared, ExpenseDraftStep::STORE, 'expense.add.store.unavailable_generic');
        } elseif ($exception instanceof CategoryNotFoundException) {
            $this->handleDefiniteRejection($context, $session, $attemptPrepared, ExpenseDraftStep::CATEGORY, 'expense.add.category.unavailable_generic');
        } elseif ($exception instanceof InvalidValueException) {
            $this->handleInvalidValue($context, $session, $attemptPrepared, $exception);
        } elseif ($exception instanceof NotFamilyMemberException) {
            $this->draftService->discardAfterMembershipLoss($session->draft, $context->user->getId(), $context->activeFamily->getId());
            $session->draft->setStatus(ExpenseDraftStatus::DISCARDED);
            $this->saveScreen->showMembershipLost($context);
        } else {
            $this->logUnknownOutcome($context, $session, $exception);
            $session->draft->setStatus(ExpenseDraftStatus::SAVE_UNKNOWN);
            $session->interaction->setCardMessage($this->saveScreen->showSaveUnknown($context, $session));
        }
    }

    public function handleCancel(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, string $action): void
    {
        if ($action === CallbackActions::EXPENSE_CANCEL_NO) {
            $session->interaction->setStep(ExpenseDraftStep::REVIEW);
            $this->saveScreen->renderUnknownReview($context, $session);
            return;
        }
        if ($action !== CallbackActions::EXPENSE_CANCEL_YES) {
            $this->saveScreen->renderCancelConfirmation($context, $session);
            return;
        }
        $committed = $this->checkCommitted($context, $session);
        if ($committed === null) {
            $this->saveScreen->showSaveUnknown($context, $session);
            return;
        }
        if ($committed) {
            $session->draft->setStatus(ExpenseDraftStatus::SAVED);
            $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
            return;
        }
        try {
            $this->messageBus->dispatchCommand(new FailExpenseSaveAttemptCommand(
                $context->user->getId(),
                $context->activeFamily->getId(),
                $session->draft->idempotencyKey,
            ));
        } catch (Throwable) {
            $this->logUnknownOutcome($context, $session);
            $this->saveScreen->showSaveUnknown($context, $session);
            return;
        }
        $this->draftService->removeDraft($context->user->getId(), $context->activeFamily->getId());
        $session->draft->setStatus(ExpenseDraftStatus::DISCARDED);
        $session->interaction->setCardMessage($this->saveScreen->showCancelDone($context, $session));
    }

    public function requestCancel(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $committed = $this->checkCommitted($context, $session);
        if ($committed === null) {
            $this->saveScreen->showSaveUnknown($context, $session);
            return;
        }
        if ($committed) {
            $session->draft->setStatus(ExpenseDraftStatus::SAVED);
            $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
            return;
        }
        $session->interaction->setStep(ExpenseDraftStep::CANCEL_CONFIRM);
        $this->saveScreen->renderCancelConfirmation($context, $session);
    }

    private function handleDefiniteRejection(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        bool $attemptPrepared,
        ExpenseDraftStep $step,
        string $messageKey,
    ): void {
        if (!$this->markAttemptFailed($context, $session, $attemptPrepared)) {
            return;
        }
        $session->draft->setStatus(ExpenseDraftStatus::ACTIVE);
        $session->interaction->setStep($step, returnStep: 'review');
        $error = $this->screen->trans($messageKey, $context);
        if ($step === ExpenseDraftStep::STORE) {
            $session->interaction->setCardMessage($this->storeScreen->renderList($context, $session, $session->interaction->cardMessageId, errorMessage: $error));
        } else {
            $session->interaction->setCardMessage($this->categoryScreen->render($context, $session, $session->interaction->cardMessageId, $messageKey));
        }
    }

    private function handleInvalidValue(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        bool $attemptPrepared,
        InvalidValueException $exception,
    ): void {
        if (!$this->markAttemptFailed($context, $session, $attemptPrepared)) {
            return;
        }
        $message = $this->exceptionMapper->map($exception);
        $error = $this->translator->trans($message->getMessage(), $message->getParameters(), null, $context->language);
        $step = match ($exception->errorType) {
            ErrorType::PURCHASE_DATE_IN_FUTURE => ExpenseDraftStep::DATE,
            ErrorType::EXPENSE_ALLOCATION_EMPTY,
            ErrorType::EXPENSE_ALLOCATION_LIMIT_EXCEEDED,
            ErrorType::EXPENSE_ALLOCATION_INVALID_AMOUNT,
            ErrorType::EXPENSE_ALLOCATION_DUPLICATE_CATEGORY,
            ErrorType::EXPENSE_ALLOCATION_TOTAL_EXCEEDED,
            ErrorType::EXPENSE_ALLOCATION_TOTAL_MISMATCH => ExpenseDraftStep::CATEGORY,
            default => ExpenseDraftStep::AMOUNT,
        };
        $session->draft->setStatus(ExpenseDraftStatus::ACTIVE);
        $session->interaction->setStep($step, returnStep: 'review');
        if ($step === ExpenseDraftStep::DATE) {
            $session->interaction->setCardMessage($this->screen->renderDatePrompt($context, $session, $session->interaction->cardMessageId, errorText: $error));
        } elseif ($step === ExpenseDraftStep::CATEGORY) {
            $session->interaction->setCardMessage($this->categoryScreen->render($context, $session, $session->interaction->cardMessageId, errorText: $error));
        } else {
            $session->interaction->setCardMessage($this->amountScreen->renderAmount($context, $session, $session->interaction->cardMessageId, errorText: $error));
        }
    }

    private function markAttemptFailed(TelegramFamilyMemberContext $context, ExpenseDraftSession $session, bool $attemptPrepared): bool
    {
        if (!$attemptPrepared) {
            return true;
        }
        try {
            $this->messageBus->dispatchCommand(new FailExpenseSaveAttemptCommand(
                $context->user->getId(),
                $context->activeFamily->getId(),
                $session->draft->idempotencyKey,
            ));
        } catch (Throwable) {
            $session->draft->setStatus(ExpenseDraftStatus::SAVE_UNKNOWN);
            $session->interaction->setCardMessage($this->saveScreen->showSaveUnknown($context, $session));
            $this->logUnknownOutcome($context, $session);
            return false;
        }
        return true;
    }

    private function logUnknownOutcome(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?Throwable $exception = null,
    ): void {
        $logContext = [
            'user_id' => $context->user->getId()->toRfc4122(),
            'family_id' => $context->activeFamily->getId()->toRfc4122(),
            'idempotency_key_hash' => hash('sha256', $session->draft->idempotencyKey),
        ];
        if ($exception !== null) {
            $logContext['exception'] = $exception;
        }
        $this->logger->error('Expense save outcome is unknown.', $logContext);
    }

    private function checkCommitted(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): ?bool
    {
        try {
            return $this->draftService->isSaveAttemptCompleted(
                $session->draft,
                $context->user->getId(),
                $context->activeFamily->getId(),
            );
        } catch (Throwable) {
            $this->logUnknownOutcome($context, $session);
            return null;
        }
    }
}
