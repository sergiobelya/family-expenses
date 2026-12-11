<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Command\AllocationItem;
use App\Expense\Application\Command\EditExpenseCommand;
use App\Expense\Domain\Exception\CategoryNotFoundException;
use App\Expense\Domain\Exception\ExpenseNotAuthorException;
use App\Expense\Domain\Exception\ExpenseRevisionConflictException;
use App\Expense\Domain\Exception\ExpenseNotFoundException;
use App\Expense\Domain\Exception\ExpenseConversionValidationError;
use App\Expense\Domain\Exception\InvalidExpenseConversionException;
use App\Expense\Domain\Exception\StoreNotFoundException;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\DateParser;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use Psr\Log\LoggerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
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
        if (!$this->sessionValidator->canSaveConversion(
            $session,
            CurrencyCode::fromString($context->activeFamily->reportingCurrency),
        )) {
            $key = 'expense.history.edit.conversion_waiting';
            $this->answer($update, $context, $key, true);
            $this->sessionPresenter->render($context, $state, $session, error: $this->trans($context, $key));
            return;
        }
        $dateResult = $this->dateParser->parse(
            $session->purchaseDate->setTimezone(new \DateTimeZone($context->activeFamily->timezone))->format('Y-m-d'),
            new \DateTimeZone($context->activeFamily->timezone),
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
                familyId: $context->activeFamily->familyId,
                userId: $context->user->getId(),
                storeId: $session->storeId,
                amount: $session->amount,
                currency: $session->currency,
                allocations: $allocations,
                purchaseDate: $dateResult['date'],
                expectedVersion: $session->expenseVersion,
                reportingCurrency: CurrencyCode::fromString($context->activeFamily->reportingCurrency),
                expectedProvider: $context->activeFamily->defaultExchangeRateProvider,
                expectedTimezone: Timezone::fromString($context->activeFamily->timezone),
                conversion: $session->saveWithoutConversion ? null : $session->conversionDraft?->selectedSnapshot(),
                saveWithoutConversion: $session->saveWithoutConversion,
            ));
        } catch (ExpenseNotFoundException|ExpenseNotAuthorException|NotFamilyMemberException) {
            $this->answer($update, $context, 'expense.history.edit.access_lost', true);
            $this->sessionPresenter->returnToHistory($context, $state, 'expense.history.unavailable');
            return;
        } catch (ExpenseRevisionConflictException) {
            $this->answer($update, $context, 'expense.history.edit.stale_revision', true);
            $this->sessionPresenter->returnToDetails($context, $state, 'expense.history.edit.stale_revision');
            return;
        } catch (StoreNotFoundException|CategoryNotFoundException $exception) {
            $error = $this->exceptionText($exception, $context);
            $this->answer($update, $context, $error, true);
            $this->sessionPresenter->render($context, $state, $session, error: $error);
            return;
        } catch (Throwable $exception) {
            if ($this->hasCause($exception, ExpenseRevisionConflictException::class)
                || $this->hasCause($exception, OptimisticLockException::class)
            ) {
                $this->answer($update, $context, 'expense.history.edit.stale_revision', true);
                $this->sessionPresenter->returnToDetails($context, $state, 'expense.history.edit.stale_revision');
                return;
            }
            $settingsException = $this->findCause($exception, InvalidExpenseConversionException::class);
            if ($settingsException instanceof InvalidExpenseConversionException && in_array($settingsException->reason, [
                ExpenseConversionValidationError::FAMILY_SETTINGS_CHANGED,
                ExpenseConversionValidationError::REPORTING_CURRENCY_CHANGED,
            ], true)) {
                $key = 'expense.history.edit.conversion_settings_changed';
                $this->answer($update, $context, $key, true);
                $this->sessionPresenter->render($context, $state, $session, error: $this->trans($context, $key));
                return;
            }
            $this->logger->error('Failed to save edited expense.', [
                'expenseId' => (string) $session->expenseId,
                'familyId' => (string) $context->activeFamily->familyId,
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

    /** @param class-string<Throwable> $class */
    private function hasCause(Throwable $exception, string $class): bool
    {
        return $this->findCause($exception, $class) !== null;
    }

    /** @param class-string<Throwable> $class */
    private function findCause(Throwable $exception, string $class): ?Throwable
    {
        if ($exception instanceof $class) {
            return $exception;
        }
        if ($exception instanceof HandlerFailedException) {
            $wrapped = $exception->getWrappedExceptions($class, true);
            if (isset($wrapped[0])) {
                return $wrapped[0];
            }
        }

        return $exception->getPrevious() === null ? null : $this->findCause($exception->getPrevious(), $class);
    }

    private function trans(TelegramFamilyMemberContext $context, string $key): string
    {
        return $this->translator->trans($key, [], null, $context->language);
    }
}
