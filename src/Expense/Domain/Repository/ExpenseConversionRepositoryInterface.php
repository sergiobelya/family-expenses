<?php

namespace App\Expense\Domain\Repository;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Expense\Domain\Entity\ExpenseConversion;
use DateTimeImmutable;

interface ExpenseConversionRepositoryInterface
{
    public function findLatestApplicable(
        FamilyId $familyId,
        ExpenseId $expenseId,
        CurrencyCode $sourceCurrency,
        CurrencyCode $targetCurrency,
    ): ?ExpenseConversion;

    public function saveNewVersion(ExpenseConversion $conversion): ExpenseConversion;

    public function supersedeCurrent(
        FamilyId $familyId,
        ExpenseId $expenseId,
        CurrencyCode $targetCurrency,
        DateTimeImmutable $supersededAt,
    ): void;
}
