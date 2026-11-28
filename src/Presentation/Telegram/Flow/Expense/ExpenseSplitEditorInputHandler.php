<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\InvalidValueException;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftStep;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\ExceptionMapper\CoreExceptionMapper;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseSplitEditorInputHandler
{
    public function __construct(
        private AmountParser $amountParser,
        private CoreExceptionMapper $exceptionMapper,
        private ExpenseSplitEditorCallbackHandler $callbackHandler,
        private ExpenseSplitEditorScreen $screen,
        private ExpenseSplitCalculator $calculator,
        private TranslatorInterface $translator,
    ) {
    }

    public function handle(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $text
    ): ExpenseDraft {
        if ($draft->currentStep === ExpenseDraftStep::SPLIT_SEARCH) {
            $query = trim($text);
            $draft->setCategoryFlowState(
                $query === '' ? null : $query,
                0,
                useRemaining: $draft->categoryFlow->useRemaining
            );
            $this->screen->render(
                $context,
                $draft,
                $draft->cardMessageId,
                $query === '' ? 'expense.add.category.search.empty' : null
            );

            return $draft;
        }
        if ($draft->currentStep !== ExpenseDraftStep::SPLIT_AMOUNT) {
            return $draft;
        }

        return $this->handleAmount($context, $draft, $text);
    }

    private function handleAmount(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        string $rawAmount
    ): ExpenseDraft {
        $currency = $this->calculator->currency($context, $draft);
        try {
            $amount = $this->amountParser->parse($rawAmount, $currency)->toDecimalString();
        } catch (InvalidValueException $exception) {
            $message = $this->exceptionMapper->map($exception);
            $parameters = $message->getParameters();
            $parameters['%{currency}'] = $currency;
            $error = $this->translator->trans($message->getMessage(), $parameters, null, $context->language);
            $this->screen->render($context, $draft, $draft->cardMessageId, errorText: $error);
            return $draft;
        }

        return $this->callbackHandler->saveTargetAmount($context, $draft, $amount);
    }
}
