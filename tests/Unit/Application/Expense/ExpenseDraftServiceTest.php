<?php

namespace App\Tests\Unit\Application\Expense;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftConcurrencyException;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Domain\Entity\ExpenseSaveAttempt;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptId;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;

final class ExpenseDraftServiceTest extends TestCase
{
    public function testCompletedSaveCanResolveItsFamilyScopedExpenseId(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $draft = $this->draft($userId, $familyId, ExpenseDraftStatus::SAVED);
        $expenseId = ExpenseId::generate();
        $attempt = ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $userId,
            $familyId,
            $draft->idempotencyKey,
            new DateTimeImmutable(),
        );
        $attempt->markCompleted($expenseId, new DateTimeImmutable());

        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);
        $attempts = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $attempts->expects(self::once())
            ->method('findByIdempotencyKey')
            ->with($draft->idempotencyKey, $familyId)
            ->willReturn($attempt);

        $resolvedId = $this->service(
            $this->createMock(ExpenseDraftRepositoryInterface::class),
            $authorization,
            $attempts,
        )->getCompletedExpenseId($draft, $userId, $familyId);

        self::assertSame($expenseId, $resolvedId);
    }

    public function testCreateInitializesDraftBeforeItsFirstPersistence(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $purchaseDate = new DateTimeImmutable('2026-11-26T00:00:00+00:00');
        $draftRepository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $draftRepository->expects(self::once())
            ->method('save')
            ->with(self::callback(static function (ExpenseDraft $draft) use ($userId, $familyId, $purchaseDate): bool {
                self::assertTrue($draft->userId->equals($userId));
                self::assertTrue($draft->familyId->equals($familyId));
                self::assertSame(ExpenseDraftStatus::ACTIVE, $draft->status);
                self::assertSame($purchaseDate, $draft->purchaseDate);

                return true;
            }));
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $draft = $this->service($draftRepository, $authorization)->createDraft(
            $userId,
            $familyId,
            $purchaseDate,
        );

        self::assertSame(ExpenseDraftStatus::ACTIVE, $draft->status);
        self::assertSame($purchaseDate, $draft->purchaseDate);
    }

    public function testCreateDraftUsesCurrentRevisionWhenReplacingTerminalDraft(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $existingDraft = $this->draft($userId, $familyId, ExpenseDraftStatus::DISCARDED);
        $existingDraft->persistenceRevision = 7;
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())->method('find')->with($userId, $familyId)->willReturn($existingDraft);
        $repository->expects(self::once())
            ->method('save')
            ->with(self::callback(static fn(ExpenseDraft $draft): bool => $draft->persistenceRevision === 7));
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $draft = $this->service($repository, $authorization)->createDraft(
            $userId,
            $familyId,
            new DateTimeImmutable('today'),
        );

        self::assertSame(7, $draft->persistenceRevision);
    }

    public function testCreateDraftDoesNotReplaceAnExistingActiveDraft(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $existingDraft = $this->draft($userId, $familyId, ExpenseDraftStatus::ACTIVE);
        $existingDraft->persistenceRevision = 7;
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())->method('find')->with($userId, $familyId)->willReturn($existingDraft);
        $repository->expects(self::never())->method('save');
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $this->expectException(ExpenseDraftConcurrencyException::class);
        $this->service($repository, $authorization)->createDraft(
            $userId,
            $familyId,
            new DateTimeImmutable('today'),
        );
    }

    public function testCreateDraftDoesNotReplaceExpiredSaveUnknownDraftWithPendingAttempt(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $existingDraft = $this->draft($userId, $familyId, ExpenseDraftStatus::SAVE_UNKNOWN);
        $existingDraft->expiresAt = new DateTimeImmutable('-2 days');
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::never())->method('find');
        $repository->expects(self::never())->method('save');
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);
        $saveAttempt = ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $userId,
            $familyId,
            $existingDraft->idempotencyKey,
            new DateTimeImmutable(),
        );
        $saveAttemptRepository = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $saveAttemptRepository->expects(self::once())
            ->method('findLastPendingByUserAndFamily')
            ->with($userId, $familyId)
            ->willReturn($saveAttempt);

        $this->expectException(ExpenseDraftConcurrencyException::class);
        $this->service($repository, $authorization, $saveAttemptRepository)->createDraft(
            $userId,
            $familyId,
            new DateTimeImmutable('today'),
        );
    }

    public function testCreateDraftCanReplaceExpiredDurableDraftAfterAttemptResolution(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $existingDraft = $this->draft($userId, $familyId, ExpenseDraftStatus::SAVE_UNKNOWN);
        $existingDraft->expiresAt = new DateTimeImmutable('-2 days');
        $existingDraft->persistenceRevision = 7;
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())->method('find')->with($userId, $familyId)->willReturn($existingDraft);
        $repository->expects(self::once())
            ->method('save')
            ->with(self::callback(static fn(ExpenseDraft $draft): bool => $draft->persistenceRevision === 7));
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);
        $saveAttemptRepository = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $saveAttemptRepository->expects(self::once())
            ->method('findLastPendingByUserAndFamily')
            ->with($userId, $familyId)
            ->willReturn(null);

        $draft = $this->service($repository, $authorization, $saveAttemptRepository)->createDraft(
            $userId,
            $familyId,
            new DateTimeImmutable('today'),
        );

        self::assertSame(7, $draft->persistenceRevision);
    }

    public function testCreateDraftCanReplaceAnExpiredDraftUsingItsRevision(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $existingDraft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable('-2 days'));
        $existingDraft->persistenceRevision = 7;
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())->method('find')->with($userId, $familyId)->willReturn($existingDraft);
        $repository->expects(self::once())
            ->method('save')
            ->with(self::callback(static fn(ExpenseDraft $draft): bool => $draft->persistenceRevision === 7));
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $draft = $this->service($repository, $authorization)->createDraft(
            $userId,
            $familyId,
            new DateTimeImmutable('today'),
        );

        self::assertSame(7, $draft->persistenceRevision);
    }

    public function testCreateDraftIsBlockedWhenPendingSaveAttemptExistsWithoutDraft(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::never())->method('find');
        $repository->expects(self::never())->method('save');
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);
        $saveAttempt = ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $userId,
            $familyId,
            'unresolved-idempotency-key',
            new DateTimeImmutable(),
        );
        $saveAttemptRepository = $this->createMock(ExpenseSaveAttemptRepositoryInterface::class);
        $saveAttemptRepository->expects(self::once())
            ->method('findLastPendingByUserAndFamily')
            ->with($userId, $familyId)
            ->willReturn($saveAttempt);

        $this->expectException(ExpenseDraftConcurrencyException::class);
        $this->service($repository, $authorization, $saveAttemptRepository)->createDraft(
            $userId,
            $familyId,
            new DateTimeImmutable('today'),
        );
    }

    public function testExpiredDraftRemovalUsesTheRevisionThatWasRead(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $expiredDraft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable('-2 days'));
        $expiredDraft->persistenceRevision = 12;
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())->method('find')->with($userId, $familyId)->willReturn($expiredDraft);
        $repository->expects(self::once())->method('remove')->with($userId, $familyId, 12);
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        self::assertNull($this->service($repository, $authorization)->findActiveDraft($userId, $familyId));
    }

    public function testSaveDraftPersistsTheRefreshedInactivityExpiry(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable('2025-01-01T00:00:00+00:00'));
        $draft->setAmount('12.00', 'PLN');
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('save')
            ->with(self::callback(static function (ExpenseDraft $savedDraft): bool {
                self::assertGreaterThan(new DateTimeImmutable('2025-01-02T00:00:00+00:00'), $savedDraft->expiresAt);

                return true;
            }));
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $this->service($repository, $authorization)->saveDraft($draft, $userId, $familyId);

        self::assertFalse($draft->isExpired());
    }

    public function testPauseDraftTransitionsActiveDraftForRequestedFamily(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $draft = $this->draft($userId, $familyId, ExpenseDraftStatus::ACTIVE);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())->method('save')->with($draft);
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $this->service($repository, $authorization)->pauseDraft($draft, $userId, $familyId);

        self::assertSame(ExpenseDraftStatus::PAUSED, $draft->status);
    }

    public function testResumeDraftTransitionsPausedDraftForRequestedFamily(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $draft = $this->draft($userId, $familyId, ExpenseDraftStatus::PAUSED);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())->method('save')->with($draft);
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $this->service($repository, $authorization)->resumeDraft($draft, $userId, $familyId);

        self::assertSame(ExpenseDraftStatus::ACTIVE, $draft->status);
    }

    public function testPauseDraftRejectsAnotherRequestedFamily(): void
    {
        $userId = UserId::generate();
        $draftFamilyId = FamilyId::generate();
        $requestedFamilyId = FamilyId::generate();
        $draft = $this->draft($userId, $draftFamilyId, ExpenseDraftStatus::ACTIVE);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::never())->method('save');
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($requestedFamilyId, $userId);

        $this->expectException(LogicException::class);
        $this->service($repository, $authorization)->pauseDraft($draft, $userId, $requestedFamilyId);
    }

    public function testResumeDraftRejectsAnotherRequestedFamily(): void
    {
        $userId = UserId::generate();
        $draftFamilyId = FamilyId::generate();
        $requestedFamilyId = FamilyId::generate();
        $draft = $this->draft($userId, $draftFamilyId, ExpenseDraftStatus::PAUSED);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::never())->method('save');
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($requestedFamilyId, $userId);

        $this->expectException(LogicException::class);
        $this->service($repository, $authorization)->resumeDraft($draft, $userId, $requestedFamilyId);
    }

    public function testPauseDraftRejectsInvalidStatusTransition(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $draft = $this->draft($userId, $familyId, ExpenseDraftStatus::PAUSED);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::never())->method('save');
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $this->expectException(LogicException::class);
        $this->service($repository, $authorization)->pauseDraft($draft, $userId, $familyId);
    }

    public function testResumeDraftRejectsInvalidStatusTransition(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $draft = $this->draft($userId, $familyId, ExpenseDraftStatus::ACTIVE);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::never())->method('save');
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember')->with($familyId, $userId);

        $this->expectException(LogicException::class);
        $this->service($repository, $authorization)->resumeDraft($draft, $userId, $familyId);
    }

    private function service(
        ExpenseDraftRepositoryInterface $draftRepository,
        ExpenseAuthorizationService $authorization,
        ?ExpenseSaveAttemptRepositoryInterface $saveAttemptRepository = null,
    ): ExpenseDraftService {
        return new ExpenseDraftService(
            $draftRepository,
            $authorization,
            $saveAttemptRepository ?? $this->createMock(ExpenseSaveAttemptRepositoryInterface::class),
        );
    }

    private function draft(UserId $userId, FamilyId $familyId, ExpenseDraftStatus $status): ExpenseDraft
    {
        $draft = ExpenseDraft::createNew($userId, $familyId, new DateTimeImmutable());
        $draft->status = $status;

        return $draft;
    }
}
