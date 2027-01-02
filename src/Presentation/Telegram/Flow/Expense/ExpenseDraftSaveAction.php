<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\ErrorType;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Command\AddExpenseCommand;
use App\Expense\Application\Command\FailExpenseSaveAttemptCommand;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Validation\ExpenseInput;
use App\Expense\Application\Validation\ExpenseInputValidator;
use App\Expense\Domain\Exception\CategoryNotFoundException;
use App\Expense\Domain\Exception\ExpenseConversionValidationError;
use App\Expense\Domain\Exception\InvalidExpenseConversionException;
use App\Expense\Domain\Exception\StoreNotFoundException;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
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
        private ExpenseDraftSaveChoiceSelector $saveChoiceSelector,
        private ExpenseDraftSaveCommandDispatcher $saveCommandDispatcher,
        private ExpenseInputValidator $inputValidator,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionRepository,
        private MessageBusDispatcherInterface $messageBus,
        private CoreExceptionMapper $exceptionMapper,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {}

    public function save(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ?bool $saveWithoutConversion = null,
        ?int $updateId = null,
    ): void {
        $choice = $this->saveChoiceSelector->select($context, $session->draft, $saveWithoutConversion);
        if ($choice === null) {
            $this->screen->renderReviewSummary(
                $context,
                $session,
                $session->interaction->cardMessageId,
                updateId: $updateId,
            );
            return;
        }

        $commandExecutionKey = $updateId === null
            ? null
            : TelegramUpdateIdempotencyKey::forUpdate($updateId, 'expense.add');
        $validation = $this->inputValidator->validate($this->input($context, $session, $choice, $commandExecutionKey));
        if (!$validation->isValid()) {
            $problem = $validation->problems[0] ?? throw new \LogicException('An invalid expense input must contain a problem.');
            $this->handleInvalidValue(
                $context,
                $session,
                false,
                new InvalidValueException($problem->errorType, $problem->properties),
            );
            return;
        }

        $command = $validation->command;
        if ($command === null) {
            throw new \LogicException('A valid expense input must have a prepared command.');
        }

        $session->draft->setSaveWithoutConversion($choice->saveWithoutConversion);
        $this->persistSavingState($context, $session);
        $this->dispatchSave($context, $session, $command, $updateId);
    }

    private function input(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        ExpenseDraftSaveChoice $choice,
        ?string $commandExecutionIdempotencyKey,
    ): ExpenseInput {
        $draft = $session->draft;

        return new ExpenseInput(
            familyId: $context->activeFamily->familyId,
            userId: $context->user->getId(),
            storeId: $draft->storeId ?? throw new \LogicException('A complete expense draft must have a store.'),
            amount: $draft->amount ?? throw new \LogicException('A complete expense draft must have an amount.'),
            currency: $draft->currency ?? throw new \LogicException('A complete expense draft must have a currency.'),
            allocations: $draft->categoryAllocations,
            purchaseDate: $draft->purchaseDate ?? throw new \LogicException('A complete expense draft must have a purchase date.'),
            expectedReportingCurrency: $context->activeFamily->reportingCurrency,
            expectedProvider: $context->activeFamily->defaultExchangeRateProvider,
            expectedTimezone: $context->activeFamily->timezone,
            idempotencyKey: $draft->idempotencyKey,
            conversion: $choice->conversion,
            saveWithoutConversion: $choice->saveWithoutConversion,
            conversionRequestedProvider: $choice->requestedProvider,
            commandExecutionIdempotencyKey: $commandExecutionIdempotencyKey,
        );
    }

    private function persistSavingState(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $session->draft->setStatus(ExpenseDraftStatus::SAVING);
        $this->draftService->saveDraft($session->draft, $context->user->getId(), $context->activeFamily->familyId);
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $this->interactionRepository->saveInteractionState($session->draft, $session->interaction);
    }

    private function dispatchSave(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        AddExpenseCommand $command,
        ?int $updateId,
    ): void {
        $attemptPrepared = false;
        try {
            $this->saveCommandDispatcher->prepare($command);
            $attemptPrepared = true;
            $this->saveCommandDispatcher->dispatch($command);
            $this->completeSuccessfulSave($context, $session);
        } catch (Throwable $exception) {
            $this->handleSaveFailure($context, $session, $attemptPrepared, $exception, $updateId);
        }
    }

    private function completeSuccessfulSave(TelegramFamilyMemberContext $context, ExpenseDraftSession $session): void
    {
        $session->draft->setStatus(ExpenseDraftStatus::SAVED);
        $session->interaction->setCardMessage($this->saveScreen->renderSuccess($context, $session));
    }


    private function handleSaveFailure(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        bool $attemptPrepared,
        Throwable $exception,
        ?int $updateId,
    ): void {
        $exception = $this->unwrapHandlerException($exception);
        if ($exception instanceof StoreNotFoundException) {
            $this->handleDefiniteRejection($context, $session, $attemptPrepared, ExpenseDraftStep::STORE, 'expense.add.store.unavailable_generic');
        } elseif ($exception instanceof CategoryNotFoundException) {
            $this->handleDefiniteRejection($context, $session, $attemptPrepared, ExpenseDraftStep::CATEGORY, 'expense.add.category.unavailable_generic');
        } elseif ($exception instanceof InvalidValueException) {
            $this->handleInvalidValue($context, $session, $attemptPrepared, $exception);
        } elseif ($exception instanceof InvalidExpenseConversionException) {
            $this->handleConversionRejection($context, $session, $attemptPrepared, $exception, $updateId);
        } elseif ($exception instanceof NotFamilyMemberException) {
            $this->draftService->discardAfterMembershipLoss($session->draft, $context->user->getId(), $context->activeFamily->familyId);
            $session->draft->setStatus(ExpenseDraftStatus::DISCARDED);
            $this->saveScreen->showMembershipLost($context);
        } else {
            $this->logUnknownOutcome($context, $session, $exception);
            $session->draft->setStatus(ExpenseDraftStatus::SAVE_UNKNOWN);
            $session->interaction->setCardMessage($this->saveScreen->showSaveUnknown($context, $session));
        }
    }

    private function unwrapHandlerException(Throwable $exception): Throwable
    {
        while ($exception instanceof HandlerFailedException) {
            $wrapped = $exception->getWrappedExceptions();
            if ($wrapped === []) {
                break;
            }
            $exception = reset($wrapped);
        }

        return $exception;
    }

    private function handleConversionRejection(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $session,
        bool $attemptPrepared,
        InvalidExpenseConversionException $exception,
        ?int $updateId,
    ): void {
        if (!$this->markAttemptFailed($context, $session, $attemptPrepared)) {
            return;
        }

        $session->draft->setStatus(ExpenseDraftStatus::ACTIVE);
        $session->draft->setConversionDraft(null);
        $session->draft->setSaveWithoutConversion(false);
        $session->interaction->setStep(ExpenseDraftStep::REVIEW);
        $errorKey = match ($exception->reason) {
            ExpenseConversionValidationError::REPORTING_CURRENCY_CHANGED => 'expense.add.review.reporting_currency_changed',
            ExpenseConversionValidationError::RATE_REQUIRED => 'expense.add.review.rate_required',
            default => 'expense.add.review.conversion_invalid',
        };
        $session->interaction->setCardMessage($this->screen->renderReviewSummary(
            $context,
            $session,
            $session->interaction->cardMessageId,
            $errorKey,
            $updateId,
        ));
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
                $context->activeFamily->familyId,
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
            'family_id' => $context->activeFamily->familyId->toRfc4122(),
            'idempotency_key_hash' => hash('sha256', $session->draft->idempotencyKey),
        ];
        if ($exception !== null) {
            $logContext['exception'] = $exception;
        }
        $this->logger->error('Expense save outcome is unknown.', $logContext);
    }

}
