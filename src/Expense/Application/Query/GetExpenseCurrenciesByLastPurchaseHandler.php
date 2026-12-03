<?php

namespace App\Expense\Application\Query;

use App\Core\Application\Currency;
use App\Core\Application\CurrencyCatalog;
use App\Expense\Application\ExpenseAuthorizationService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetExpenseCurrenciesByLastPurchaseHandler
{
    public function __construct(
        private ExpenseHistoryReadRepositoryInterface $historyReadRepository,
        private ExpenseAuthorizationService $authorization,
        private CurrencyCatalog $currencyCatalog,
    ) {}

    /**
     * @return list<Currency>
     */
    public function __invoke(GetExpenseCurrenciesByLastPurchaseQuery $query): array
    {
        $this->authorization->assertMember($query->familyId, $query->requestedByUserId);

        return $this->currencyCatalog->forCodes(
            $this->historyReadRepository->findCurrenciesByLastPurchase($query->familyId),
            $query->locale,
        );
    }
}
