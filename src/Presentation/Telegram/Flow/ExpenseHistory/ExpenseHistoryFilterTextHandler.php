<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\Exception\InvalidValueException;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseHistoryFilterTextHandler
{
    public function __construct(
        private ExpenseHistoryFilterScreen $filterScreen,
        private ExpenseHistoryDateRangeParser $dateRangeParser,
        private ExpenseHistoryAmountRangeParser $amountRangeParser,
        private CoreExceptionMapper $exceptionMapper,
        private TranslatorInterface $translator,
    ) {}

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): void {
        if (!$state->view->awaitsTextInput() || !$this->isCurrentContext($state, $context)) {
            return;
        }

        if ($state->view === ExpenseHistoryView::DATE_INPUT) {
            $this->handleDateInput($update, $context, $state);
            return;
        }

        $this->handleAmountInput($update, $context, $state);
    }

    private function handleDateInput(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): void {
        $result = $this->dateRangeParser->parse($update->text ?? '', $context->activeFamily->getTimezone()->toDateTimeZone());
        if ($result->errorKey !== null) {
            $this->filterScreen->renderAndSave($context, $state, $this->dateError($result->errorKey, $context));
            return;
        }

        $filters = $this->editingFilters($state)->withPurchaseDateRange($result->range?->from, $result->range?->to);
        $this->filterScreen->renderAndSave($context, $state->transitionTo(
            ExpenseHistoryView::FILTERS,
            $filters,
            editingCurrency: $state->editingCurrency,
        ));
    }

    private function handleAmountInput(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
    ): void {
        $currency = $state->editingCurrency ?? (string) $context->activeFamily->getReportingCurrency();
        try {
            $range = $this->amountRangeParser->parse($update->text ?? '', $currency);
        } catch (InvalidValueException $exception) {
            $this->filterScreen->renderAndSave($context, $state, $this->amountError($exception, $currency, $context));
            return;
        }

        $filters = $this->editingFilters($state)->withAmountRange(
            $range->fromMinorUnits,
            $range->toMinorUnits,
            $currency,
        );
        $this->filterScreen->renderAndSave($context, $state->transitionTo(
            ExpenseHistoryView::FILTERS,
            $filters,
            editingCurrency: $currency,
        ));
    }

    private function amountError(
        InvalidValueException $exception,
        string $currency,
        TelegramFamilyMemberContext $context,
    ): string {
        $message = $this->exceptionMapper->map($exception);
        $parameters = $message->getParameters();
        $parameters['%{currency}'] = $currency;

        return $this->translator->trans($message->getMessage(), $parameters, null, $context->language);
    }

    private function dateError(string $errorKey, TelegramFamilyMemberContext $context): string
    {
        $key = match ($errorKey) {
            'date.invalid' => 'expense.add.date.invalid',
            'date.future' => 'expense.add.date.future',
            'date.too_old' => 'expense.add.date.too_old',
            default => $errorKey,
        };

        return $this->translator->trans($key, [], null, $context->language);
    }

    private function isCurrentContext(
        ExpenseHistoryInteractionState $state,
        TelegramFamilyMemberContext $context,
    ): bool {
        return $state->familyId->equals($context->activeFamily->getId()) && $state->chatId === $context->chatId;
    }

    private function editingFilters(ExpenseHistoryInteractionState $state): ExpenseHistoryFilters
    {
        return $state->editingFilters ?? new ExpenseHistoryFilters();
    }
}
