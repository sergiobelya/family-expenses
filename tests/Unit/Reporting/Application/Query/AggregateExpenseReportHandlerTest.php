<?php

namespace App\Tests\Unit\Reporting\Application\Query;

use App\Core\Domain\Exception\NotFamilyMemberException;
use App\Core\Domain\Repository\FamilyMembershipInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Reporting\Application\Query\AggregateExpenseReportHandler;
use App\Reporting\Application\Query\AggregateExpenseReportQuery;
use App\Reporting\Application\Query\ExpenseReportReadRepositoryInterface;
use App\Reporting\Application\Service\ExpenseReportAggregator;
use App\Reporting\Application\Result\ExpenseReportAggregateMapper;
use App\Reporting\Domain\Service\ExpenseReportCalculator;
use App\Reporting\Domain\Service\ExpenseReportCategoryAllocator;
use App\Reporting\Domain\Service\ExpenseReportTimeBucketFactory;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AggregateExpenseReportHandler::class)]
final class AggregateExpenseReportHandlerTest extends TestCase
{
    public function testRejectsNonMemberBeforeReadingReportData(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $membership = $this->createMock(FamilyMembershipInterface::class);
        $membership->expects(self::once())
            ->method('isMember')
            ->with($familyId, $userId)
            ->willReturn(false);
        $readRepository = $this->createMock(ExpenseReportReadRepositoryInterface::class);
        $readRepository->expects(self::never())->method('findExpenses');
        $handler = $this->handler($readRepository, $membership);

        $this->expectException(NotFamilyMemberException::class);
        $handler($this->query($familyId, $userId));
    }

    public function testAuthorizedMemberGetsAggregateOfFamilyScopedReadResult(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $membership = $this->createMock(FamilyMembershipInterface::class);
        $membership->expects(self::once())
            ->method('isMember')
            ->with($familyId, $userId)
            ->willReturn(true);
        $readRepository = $this->createMock(ExpenseReportReadRepositoryInterface::class);
        $readRepository->expects(self::once())
            ->method('findExpenses')
            ->with(
                $familyId,
                CurrencyCode::fromString('USD'),
                $this->date('2026-06-01'),
                $this->date('2026-06-30'),
            )
            ->willReturn([]);
        $handler = $this->handler($readRepository, $membership);

        $aggregate = $handler($this->query($familyId, $userId));

        self::assertSame(0, $aggregate->expenseCount);
        self::assertSame('0', $aggregate->convertedSubtotal->toDecimalString());
    }

    private function handler(
        ExpenseReportReadRepositoryInterface $readRepository,
        FamilyMembershipInterface $membership,
    ): AggregateExpenseReportHandler {
        return new AggregateExpenseReportHandler(
            $readRepository,
            new ExpenseReportAggregator(new ExpenseReportCalculator(
                new ExpenseReportCategoryAllocator(),
                new ExpenseReportTimeBucketFactory(),
            ), new ExpenseReportAggregateMapper()),
            $membership,
        );
    }

    private function query(FamilyId $familyId, UserId $userId): AggregateExpenseReportQuery
    {
        return new AggregateExpenseReportQuery(
            $familyId,
            $userId,
            CurrencyCode::fromString('USD'),
            $this->date('2026-06-01'),
            $this->date('2026-06-30'),
            ReportTimeGrouping::ENTIRE_PERIOD,
        );
    }

    private function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
