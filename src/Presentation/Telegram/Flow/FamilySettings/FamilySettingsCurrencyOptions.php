<?php

namespace App\Presentation\Telegram\Flow\FamilySettings;

use App\Core\Application\Currency;
use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseQuery;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Flow\Expense\ExpenseCurrencyOptions;

final readonly class FamilySettingsCurrencyOptions
{
    public function __construct(
        private CurrencyCatalog $currencyCatalog,
        private MessageBusDispatcherInterface $messageBusDispatcher,
    ) {}

    /** @return list<Currency> */
    public function forSelector(
        TelegramFamilyMemberContext $context,
        string $mode,
        string $currentCurrency,
        ?string $query,
    ): array {
        if ($mode === 'all') {
            return $this->currencyCatalog->all($context->language);
        }
        if ($mode === 'search') {
            return $query !== null ? $this->currencyCatalog->search($query, $context->language) : [];
        }

        return $this->recentAndQuickCurrencies($context, $currentCurrency);
    }

    /** @return list<Currency> */
    private function recentAndQuickCurrencies(TelegramFamilyMemberContext $context, string $currentCurrency): array
    {
        /** @var list<Currency> $recentCurrencies */
        $recentCurrencies = $this->messageBusDispatcher->dispatchQuery(new GetExpenseCurrenciesByLastPurchaseQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $context->language,
        ));
        $codes = ExpenseCurrencyOptions::forDraft(
            $currentCurrency,
            array_map(static fn(Currency $currency): string => $currency->code, $recentCurrencies),
        );

        return $this->currencyCatalog->forCodes(
            array_map(static fn(string $code): CurrencyCode => CurrencyCode::fromString($code), $codes),
            $context->language,
        );
    }
}
