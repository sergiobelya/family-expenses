<?php

namespace App\Tests\Unit\Application\Expense\Query;

use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\Query\ExpenseHistoryReadRepositoryInterface;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseHandler;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseQuery;
use PHPUnit\Framework\TestCase;

final class GetExpenseCurrenciesByLastPurchaseHandlerTest extends TestCase
{
    public function testChecksMembershipAndReturnsFamilyCurrenciesInRepositoryOrder(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $currencies = [CurrencyCode::fromString('EUR'), CurrencyCode::fromString('PLN')];
        $repository = $this->createMock(ExpenseHistoryReadRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findCurrenciesByLastPurchase')
            ->with($familyId)
            ->willReturn($currencies);
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $result = new GetExpenseCurrenciesByLastPurchaseHandler($repository, $authorization, new CurrencyCatalog())(
            new GetExpenseCurrenciesByLastPurchaseQuery($familyId, $userId, 'en'),
        );

        self::assertSame(['EUR', 'PLN'], array_map(static fn($currency): string => $currency->code, $result));
        self::assertNotSame('', $result[0]->localizedName);
        self::assertNotSame('', $result[1]->localizedName);
    }
}
