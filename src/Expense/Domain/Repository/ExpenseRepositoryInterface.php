<?php

namespace App\Expense\Domain\Repository;

use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Expense\Domain\Entity\Expense;

interface ExpenseRepositoryInterface
{
    public function save(Expense $expense): void;

    public function findByIdAndFamily(ExpenseId $id, FamilyId $familyId): ?Expense;

    /**
     * @return Expense[]
     */
    public function findByFamilyId(FamilyId $familyId): array;

}
