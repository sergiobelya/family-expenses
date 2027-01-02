<?php

namespace App\Family\Domain\Repository;

use App\Family\Domain\Entity\Invitation;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\InvitationId;
use DateTimeImmutable;

interface InvitationRepositoryInterface
{
    public function save(Invitation $invitation): void;

    public function findById(FamilyId $familyId, InvitationId $id): ?Invitation;

    /**
     * Global lookup by a unique token; used before the invitation's family is known.
     */
    public function findByTokenHash(string $tokenHash): ?Invitation;

    public function findFamilyIdByTokenHash(string $tokenHash): ?FamilyId;

    /** Lock and refresh an invitation row within the already locked family. */
    public function findByFamilyAndTokenHashForUpdate(FamilyId $familyId, string $tokenHash): ?Invitation;

    /** @return Invitation[] Active and unexpired invitations for the locked family. */
    public function findActiveByFamilyForUpdate(FamilyId $familyId, DateTimeImmutable $now): array;

    /**
     * @return Invitation[]
     */
    public function findByFamilyId(FamilyId $familyId): array;
}
