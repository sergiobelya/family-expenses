<?php

namespace App\Expense\Application;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftConcurrencyException;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptStatus;
use DateTimeImmutable;
use LogicException;

final readonly class ExpenseDraftService
{
    private const int COMPLETED_SAVE_RECOVERY_SECONDS = 3600;

    public function __construct(
        private ExpenseDraftRepositoryInterface $draftRepository,
        private ExpenseAuthorizationService $authorization,
        private ExpenseSaveAttemptRepositoryInterface $saveAttemptRepository,
    ) {}

    public function findDraft(
        UserId $requestedByUserId,
        FamilyId $familyId,
    ): ?ExpenseDraft {
        $this->authorization->assertMember($familyId, $requestedByUserId);
        $draft = $this->draftRepository->find($requestedByUserId, $familyId);
        if ($draft === null) {
            $latestAttempt = $this->saveAttemptRepository->findLatestByUserAndFamily($requestedByUserId, $familyId);
            if (
                $latestAttempt === null
                || $latestAttempt->isFailed()
                || $latestAttempt->snapshot === []
                || ($latestAttempt->isCompleted() && (
                    $latestAttempt->completedAt === null
                    || $latestAttempt->completedAt < new DateTimeImmutable('-' . self::COMPLETED_SAVE_RECOVERY_SECONDS . ' seconds')
                ))
            ) {
                return null;
            }
            $draft = ExpenseDraft::restoreFromSaveAttempt($latestAttempt);
            $this->draftRepository->save($draft);
        }

        if (
            !$draft->userId->equals($requestedByUserId)
            || !$draft->familyId->equals($familyId)
        ) {
            $this->draftRepository->remove($requestedByUserId, $familyId);
            return null;
        }

        return $draft;
    }

    public function findActiveDraft(UserId $requestedByUserId, FamilyId $familyId): ?ExpenseDraft
    {
        $draft = $this->findDraft($requestedByUserId, $familyId);
        if ($draft === null || $draft->status->isTerminal() || $draft->status->isDurable()) {
            return null;
        }
        if ($draft->isExpired()) {
            $this->draftRepository->remove($requestedByUserId, $familyId, $draft->persistenceRevision ?? 0);
            return null;
        }

        return $draft;
    }

    public function createDraft(
        UserId $requestedByUserId,
        FamilyId $familyId,
        DateTimeImmutable $purchaseDate,
    ): ExpenseDraft {
        $this->authorization->assertMember($familyId, $requestedByUserId);
        $this->assertNoPendingSaveAttempt($requestedByUserId, $familyId);
        $existingDraft = $this->draftRepository->find($requestedByUserId, $familyId);
        if ($existingDraft !== null && $this->cannotReplace($existingDraft)) {
            throw new ExpenseDraftConcurrencyException();
        }

        $draft = ExpenseDraft::createNew(
            userId: $requestedByUserId,
            familyId: $familyId,
            now: new DateTimeImmutable(),
        );
        $draft->persistenceRevision = $existingDraft === null
            ? null
            : ($existingDraft->persistenceRevision ?? 0);
        $draft->setPurchaseDate($purchaseDate);
        $this->draftRepository->save($draft);

        return $draft;
    }

    public function saveDraft(ExpenseDraft $draft, UserId $requestedByUserId, FamilyId $familyId): void
    {
        $this->assertDraftAccess($draft, $requestedByUserId, $familyId);
        $this->draftRepository->save($draft);
    }

    public function removeDraft(
        UserId $requestedByUserId,
        FamilyId $familyId,
        ?int $expectedRevision = null,
    ): void {
        $this->authorization->assertMember($familyId, $requestedByUserId);
        if ($expectedRevision === null) {
            $this->draftRepository->remove($requestedByUserId, $familyId);
            return;
        }

        $this->draftRepository->remove($requestedByUserId, $familyId, $expectedRevision);
    }

    public function discardAfterMembershipLoss(ExpenseDraft $draft, UserId $requestedByUserId, FamilyId $familyId): void
    {
        if (!$draft->userId->equals($requestedByUserId) || !$draft->familyId->equals($familyId)) {
            throw new LogicException('Expense draft does not belong to the requested user and family.');
        }
        $this->draftRepository->remove($requestedByUserId, $familyId, $draft->persistenceRevision);
    }

    public function isSaveAttemptCompleted(ExpenseDraft $draft, UserId $requestedByUserId, FamilyId $familyId): bool
    {
        $this->assertDraftAccess($draft, $requestedByUserId, $familyId);
        $attempt = $this->saveAttemptRepository->findByIdempotencyKey($draft->idempotencyKey, $familyId);
        return $attempt !== null
            && $attempt->userId->equals($requestedByUserId)
            && $attempt->isCompleted();
    }

    public function getSaveAttemptStatus(ExpenseDraft $draft, UserId $requestedByUserId, FamilyId $familyId): ?ExpenseSaveAttemptStatus
    {
        $this->assertDraftAccess($draft, $requestedByUserId, $familyId);
        $attempt = $this->saveAttemptRepository->findByIdempotencyKey($draft->idempotencyKey, $familyId);
        if ($attempt === null || !$attempt->userId->equals($requestedByUserId)) {
            return null;
        }
        return $attempt->status;
    }

    public function getCompletedExpenseId(
        ExpenseDraft $draft,
        UserId $requestedByUserId,
        FamilyId $familyId,
    ): ?ExpenseId {
        $this->assertDraftAccess($draft, $requestedByUserId, $familyId);
        $attempt = $this->saveAttemptRepository->findByIdempotencyKey($draft->idempotencyKey, $familyId);
        if ($attempt === null || !$attempt->userId->equals($requestedByUserId) || !$attempt->isCompleted()) {
            return null;
        }

        return $attempt->expenseId
            ?? throw new LogicException('A completed expense save attempt must reference its expense.');
    }

    public function pauseDraft(ExpenseDraft $draft, UserId $requestedByUserId, FamilyId $familyId): void
    {
        $this->assertDraftAccess($draft, $requestedByUserId, $familyId);
        $this->assertDraftStatus($draft, ExpenseDraftStatus::ACTIVE);
        $draft->setStatus(ExpenseDraftStatus::PAUSED);
        $this->draftRepository->save($draft);
    }

    public function resumeDraft(ExpenseDraft $draft, UserId $requestedByUserId, FamilyId $familyId): void
    {
        $this->assertDraftAccess($draft, $requestedByUserId, $familyId);
        $this->assertDraftStatus($draft, ExpenseDraftStatus::PAUSED);
        $draft->setStatus(ExpenseDraftStatus::ACTIVE);
        $this->draftRepository->save($draft);
    }

    public function hasActiveDraft(UserId $requestedByUserId, FamilyId $familyId): bool
    {
        return $this->findActiveDraft($requestedByUserId, $familyId) !== null;
    }

    private function assertDraftAccess(ExpenseDraft $draft, UserId $requestedByUserId, FamilyId $familyId): void
    {
        $this->authorization->assertMember($familyId, $requestedByUserId);
        if (!$draft->userId->equals($requestedByUserId) || !$draft->familyId->equals($familyId)) {
            throw new LogicException('Expense draft does not belong to the requested user and family.');
        }
    }

    private function assertDraftStatus(ExpenseDraft $draft, ExpenseDraftStatus $expectedStatus): void
    {
        if ($draft->status !== $expectedStatus) {
            throw new LogicException('Expense draft cannot transition from its current status.');
        }
    }

    private function assertNoPendingSaveAttempt(UserId $userId, FamilyId $familyId): void
    {
        if ($this->saveAttemptRepository->findLastPendingByUserAndFamily($userId, $familyId) !== null) {
            throw new ExpenseDraftConcurrencyException();
        }
    }

    private function cannotReplace(ExpenseDraft $draft): bool
    {
        return !$draft->status->isDurable()
            && !$draft->status->isTerminal()
            && !$draft->isExpired();
    }
}
