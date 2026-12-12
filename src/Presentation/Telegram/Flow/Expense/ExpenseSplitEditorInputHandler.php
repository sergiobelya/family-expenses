<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\Exception\InvalidValueException;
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
    ) {}

    public function handle(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $text,
    ): ExpenseDraftSession {
        if ($draftSession->interaction->currentStep === ExpenseDraftStep::SPLIT_SEARCH) {
            $query = trim($text);
            $draftSession->interaction->setCategoryFlowState(
                $query === '' ? null : $query,
                0,
                useRemaining: $draftSession->interaction->categoryFlow->useRemaining,
            );
            $this->screen->render(
                $context,
                $draftSession,
                $draftSession->interaction->cardMessageId,
                $query === '' ? 'expense.add.category.search.empty' : null,
            );

            return $draftSession;
        }
        if ($draftSession->interaction->currentStep !== ExpenseDraftStep::SPLIT_AMOUNT) {
            return $draftSession;
        }

        return $this->handleAmount($context, $draftSession, $text);
    }

    private function handleAmount(
        TelegramFamilyMemberContext $context,
        ExpenseDraftSession $draftSession,
        string $rawAmount,
    ): ExpenseDraftSession {
        $currency = $this->calculator->currency($context, $draftSession->draft);
        try {
            $amount = $this->amountParser->parse($rawAmount, $currency)->toDecimalString();
        } catch (InvalidValueException $exception) {
            $message = $this->exceptionMapper->map($exception);
            $parameters = $message->getParameters();
            $parameters['%{currency}'] = $currency;
            $error = $this->translator->trans($message->getMessage(), $parameters, null, $context->language);
            $this->screen->render($context, $draftSession, $draftSession->interaction->cardMessageId, errorText: $error);
            return $draftSession;
        }

        return $this->callbackHandler->saveTargetAmount($context, $draftSession, $amount);
    }
}
