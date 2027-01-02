<?php

namespace App\Family\Domain\Repository;

use App\Family\Domain\Entity\Family;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Family\Domain\ValueObject\FamilyExpenseWriteSettings;

interface FamilyRepositoryInterface
{
    public function save(Family $family): void;

    public function findById(FamilyId $id): ?Family;

    /** Serialize membership changes for this family inside the command transaction. */
    public function lockForMembershipMutation(FamilyId $id): bool;

    /** Must be called in a command transaction and held through the associated expense write. */
    public function lockForExpenseWrite(FamilyId $id): bool;

    /** The caller must hold a transaction through the associated expense write. */
    public function findReportingCurrencyForExpenseWrite(FamilyId $id): ?CurrencyCode;

    public function findExpenseWriteSettings(FamilyId $id): ?FamilyExpenseWriteSettings;

    /**
     * @param FamilyId[] $ids
     * @return Family[]
     */
    public function findByIds(array $ids): array;
}
