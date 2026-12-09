<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\Exception\InvalidValueException;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\AmountParser;
use App\Presentation\Telegram\Flow\Expense\DateParser;
use App\Presentation\Telegram\Flow\Expense\ManualExpenseRateParser;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

final readonly class ExpenseEditTextHandler
{
    private const int MAX_SEARCH_QUERY_LENGTH = 100;

    public function __construct(
        private ExpenseEditSessionPresenter $sessionPresenter,
        private ExpenseEditSessionValidator $sessionValidator,
        private AmountParser $amountParser,
        private DateParser $dateParser,
        private MapExceptionToTranslatableMessage $exceptionToMessage,
        private TranslatorInterface $translator,
        private ManualExpenseRateParser $manualRateParser,
        private ExpenseEditConversionAction $conversionAction,
    ) {}

    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
    ): void {
        $text = trim((string) $update->text);
        if (in_array($session->view, [
            ExpenseEditView::STORE_SEARCH,
            ExpenseEditView::CATEGORY_SEARCH,
            ExpenseEditView::CURRENCY_SEARCH,
            ExpenseEditView::CURRENCY_SEARCH_ALL,
        ], true)) {
            $this->handleSearchText($context, $state, $session, $text);
            return;
        }
        if (in_array($session->view, [ExpenseEditView::AMOUNT_INPUT, ExpenseEditView::ALLOCATION_AMOUNT], true)) {
            $this->handleAmountText($context, $state, $session, $text);
            return;
        }
        if ($session->view === ExpenseEditView::DATE) {
            $this->handleDateText($context, $state, $session, $text);
            return;
        }
        if ($session->view === ExpenseEditView::RATE_INPUT) {
            $this->handleRateText($context, $state, $session, $text);
        }
    }

    private function handleSearchText(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $query,
    ): void {
        if ($query === '' || mb_strlen($query) > self::MAX_SEARCH_QUERY_LENGTH) {
            $key = $query === '' ? 'expense.history.edit.search_empty' : 'expense.history.edit.search_too_long';
            $this->sessionPresenter->render($context, $state, $session, error: $this->trans($context, $key));
            return;
        }
        $view = $session->view === ExpenseEditView::STORE_SEARCH ? ExpenseEditView::STORE : $session->view;
        $next = $session->transition($view, searchQuery: $query, allocationIndex: $session->allocationIndex);
        $this->sessionPresenter->render($context, $state, $next);
    }

    private function handleAmountText(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $text,
    ): void {
        try {
            $amount = $this->amountParser->parse($text, $session->currency)->toDecimalString();
        } catch (InvalidValueException $exception) {
            $this->sessionPresenter->render($context, $state, $session, error: $this->exceptionText($exception, $context));
            return;
        }
        if ($session->view === ExpenseEditView::ALLOCATION_AMOUNT) {
            $index = $session->allocationIndex;
            if ($index === null || !isset($session->allocations[$index])) {
                return;
            }
            $allocation = $session->allocations[$index];
            $next = $session->withAllocation(
                $index,
                new ExpenseEditAllocation($allocation->categoryId, $allocation->categoryName, $amount),
            );
        } else {
            $next = $session->withAmount($amount);
        }
        $notice = $this->sessionValidator->isReadyToSave($next) ? null : 'expense.history.edit.adjust_allocations';
        $this->sessionPresenter->render($context, $state, $next, $notice);
    }

    private function handleDateText(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $text,
    ): void {
        $result = $this->dateParser->parse($text, $context->activeFamily->getTimezone()->toDateTimeZone());
        if (isset($result['error'])) {
            $this->sessionPresenter->render(
                $context,
                $state,
                $session,
                error: $this->trans($context, 'expense.add.' . $result['error']),
            );
            return;
        }
        $this->sessionPresenter->render($context, $state, $session->withPurchaseDate($result['date']));
    }

    private function handleRateText(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        ExpenseEditSession $session,
        string $text,
    ): void {
        try {
            $rate = $this->manualRateParser->parse($text);
        } catch (\InvalidArgumentException) {
            $this->sessionPresenter->render(
                $context,
                $state,
                $session,
                error: $this->trans($context, 'expense.history.edit.rate_invalid'),
            );
            return;
        }

        $next = $this->conversionAction->useManualRate($context, $session, $rate);
        if ($next === null) {
            $this->sessionPresenter->render(
                $context,
                $state,
                $session,
                error: $this->trans($context, 'expense.history.edit.stale'),
            );
            return;
        }
        $this->sessionPresenter->render($context, $state, $next);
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
