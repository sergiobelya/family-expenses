<?php

namespace App\Tests\Unit\Reporting\Application\Query;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Projection\ExpenseReportAllocation;
use App\Reporting\Application\Projection\ExpenseReportAppliedConversion;
use App\Reporting\Application\Projection\ExpenseReportReadExpense;
use App\Reporting\Application\Query\ExpenseReportReadRepositoryInterface;
use App\Reporting\Application\Query\GetExpenseReportRateRequirementsHandler;
use App\Reporting\Application\Query\GetExpenseReportRateRequirementsQuery;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class GetExpenseReportRateRequirementsHandlerTest extends TestCase
{
    public function testListsOnlyDistinctCurrenciesThatNeedRatesAndCountsTheirExpenses(): void
    {
        $familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $reportingCurrency = CurrencyCode::fromString('PLN');
        $repository = $this->createMock(ExpenseReportReadRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findExpenses')
            ->with(
                $familyId,
                $reportingCurrency,
                new DateTimeImmutable('2026-01-01', new DateTimeZone('UTC')),
                new DateTimeImmutable('2026-01-31', new DateTimeZone('UTC')),
            )
            ->willReturn([
                $this->expense('EUR'),
                $this->expense('EUR'),
                $this->expense('USD'),
                $this->expense('PLN'),
                $this->expense('GBP', hasConversion: true),
            ]);
        $membership = $this->createMock(FamilyMembershipInterface::class);
        $membership->expects(self::once())->method('isMember')->with($familyId, $userId)->willReturn(true);

        $requirements = (new GetExpenseReportRateRequirementsHandler($repository, $membership))(
            new GetExpenseReportRateRequirementsQuery(
                $familyId,
                $userId,
                $reportingCurrency,
                new DateTimeImmutable('2026-01-01', new DateTimeZone('UTC')),
                new DateTimeImmutable('2026-01-31', new DateTimeZone('UTC')),
            ),
        );

        self::assertInstanceOf(ExpenseReportRateRequirements::class, $requirements);
        self::assertSame(5, $requirements->expenseCount);
        self::assertSame(['EUR', 'USD'], array_map(
            static fn($requirement): string => (string) $requirement->sourceCurrency,
            $requirements->requirements,
        ));
        self::assertSame([2, 1], array_map(
            static fn($requirement): int => $requirement->expenseCount,
            $requirements->requirements,
        ));
    }

    public function testRejectsRequestsFromNonMembersBeforeReadingExpenses(): void
    {
        $familyId = FamilyId::fromString(Uuid::v7()->toRfc4122());
        $userId = UserId::fromString(Uuid::v7()->toRfc4122());
        $repository = $this->createMock(ExpenseReportReadRepositoryInterface::class);
        $repository->expects(self::never())->method('findExpenses');
        $membership = $this->createMock(FamilyMembershipInterface::class);
        $membership->method('isMember')->willReturn(false);

        $this->expectException(NotFamilyMemberException::class);

        (new GetExpenseReportRateRequirementsHandler($repository, $membership))(
            new GetExpenseReportRateRequirementsQuery(
                $familyId,
                $userId,
                CurrencyCode::fromString('PLN'),
                new DateTimeImmutable('2026-01-01', new DateTimeZone('UTC')),
                new DateTimeImmutable('2026-01-31', new DateTimeZone('UTC')),
            ),
        );
    }

    private function expense(string $currency, bool $hasConversion = false): ExpenseReportReadExpense
    {
        $currencyCode = CurrencyCode::fromString($currency);

        return new ExpenseReportReadExpense(
            ExpenseId::fromString(Uuid::v7()->toRfc4122()),
            '2026-01-10',
            StoreId::fromString(Uuid::v7()->toRfc4122()),
            'Store',
            '1000',
            $currencyCode,
            [new ExpenseReportAllocation(CategoryId::fromString(Uuid::v7()->toRfc4122()), 'Category', '1000')],
            $hasConversion ? new ExpenseReportAppliedConversion(
                $currencyCode,
                CurrencyCode::fromString('PLN'),
                '1000',
                '1.0000',
                null,
                'NBP',
                'NBP',
                false,
                ReportRateBasis::SAVED,
                'automatic',
            ) : null,
        );
    }
}
