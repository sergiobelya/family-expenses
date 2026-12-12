<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftSavePolicy;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseDraftSaveChoiceSelector
{
    public function __construct(private ExpenseDraftSavePolicy $savePolicy) {}

    public function select(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ?bool $saveWithoutConversion,
    ): ?ExpenseDraftSaveChoice {
        $decision = $this->savePolicy->select(
            $draft,
            CurrencyCode::fromString($context->activeFamily->reportingCurrency),
            $saveWithoutConversion,
        );

        return $decision === null
            ? null
            : new ExpenseDraftSaveChoice(
                $decision->conversion,
                $decision->requestedProvider,
                $decision->saveWithoutConversion,
            );
    }
}
