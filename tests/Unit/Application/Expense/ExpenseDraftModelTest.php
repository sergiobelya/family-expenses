<?php

namespace App\Tests\Unit\Application\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\Draft\ExpenseDraft;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Domain\Allocation\DTO\ExpenseAllocationData;
use App\Expense\Domain\Entity\ExpenseSaveAttempt;
use App\Expense\Domain\ValueObject\ExpenseSaveAttemptId;
use App\Expense\Infrastructure\Persistence\Redis\ExpenseDraftSerializer;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionState;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseDraft::class)]
#[CoversClass(ExpenseConversionDraft::class)]
#[CoversClass(ExpenseDraftInteractionState::class)]
#[CoversClass(ExpenseDraftSerializer::class)]
final class ExpenseDraftModelTest extends TestCase
{
    public function testApplicationDraftStoresExpenseContentAndExpires(): void
    {
        $now = new DateTimeImmutable();
        $draft = ExpenseDraft::createNew(UserId::generate(), FamilyId::generate(), $now);
        $draft->setAmount('125.50', 'PLN');
        $draft->setCategoryAllocations([
            new ExpenseAllocationData(CategoryId::generate(), '125.50'),
        ]);

        self::assertSame(ExpenseDraftStatus::ACTIVE, $draft->status);
        self::assertSame('125.50', $draft->amount);
        self::assertCount(1, $draft->categoryAllocations);
        self::assertSame($now, $draft->createdAt);
        self::assertFalse($draft->isExpired());

        $expired = ExpenseDraft::createNew(
            UserId::generate(),
            FamilyId::generate(),
            $now->modify('-2 days'),
        );
        self::assertTrue($expired->isExpired());
    }

    public function testMeaningfulDraftChangesRefreshExpiryButNoOpDoesNot(): void
    {
        $createdAt = new DateTimeImmutable('2025-01-01T00:00:00+00:00');
        $draft = ExpenseDraft::createNew(UserId::generate(), FamilyId::generate(), $createdAt);
        $draft->setAmount('12.50', 'PLN');
        $updatedAt = $draft->updatedAt;
        $expiresAt = $draft->expiresAt;

        $draft->setAmount('12.50', 'PLN');

        self::assertGreaterThan($createdAt, $updatedAt);
        self::assertSame($updatedAt, $draft->updatedAt);
        self::assertSame($expiresAt, $draft->expiresAt);
    }

    public function testInteractionChangesInvalidateCallbacksButCardReanchorDoesNot(): void
    {
        $state = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::STORE);
        $state->setStep(ExpenseDraftStep::AMOUNT, 'amount');
        $revision = $state->cardRevision;
        $state->setCardMessage(789);

        self::assertSame(1, $state->cardRevision);
        self::assertSame($revision, $state->cardRevision);
        self::assertSame(789, $state->cardMessageId);
    }

    public function testCancelRestoresExactPreviousStepAndPendingInput(): void
    {
        $state = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::CATEGORY_SEARCH);
        $state->setStep(ExpenseDraftStep::CATEGORY_SEARCH, 'category_search', 'review');

        $state->beginCancel();

        self::assertSame(ExpenseDraftStep::CANCEL_CONFIRM, $state->currentStep);
        self::assertTrue($state->keepEditing());
        self::assertSame(ExpenseDraftStep::CATEGORY_SEARCH, $state->currentStep);
        self::assertSame('category_search', $state->awaitingInput);
        self::assertSame('review', $state->returnStep);
    }

    public function testInteractionStateDetectsApplicationDraftChanges(): void
    {
        $draftUpdatedAt = new DateTimeImmutable('2026-01-01T12:00:00.123456+00:00');
        $state = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::STORE);
        $state->synchronizeWithDraft($draftUpdatedAt->modify('-1 second'));

        self::assertFalse($state->isSynchronizedWithDraft($draftUpdatedAt));

        $state->synchronizeWithDraft($draftUpdatedAt);
        self::assertTrue($state->isSynchronizedWithDraft($draftUpdatedAt));
    }

    public function testSerializerRoundTripsSeparateDraftAndInteractionState(): void
    {
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $draft = ExpenseDraft::createNew(UserId::generate(), FamilyId::generate(), new DateTimeImmutable());
        $draft->setStore($storeId, $categoryId);
        $draft->setAmount('125.50', 'PLN');
        $draft->setCategoryAllocations([new ExpenseAllocationData($categoryId, '125.50')]);

        $interaction = ExpenseDraftInteractionState::createNew(123, 456, ExpenseDraftStep::CATEGORY);
        $interaction->setCategoryFlowState('food', 2, $categoryId, 1, true);
        $interaction->setCardMessage(789);
        $interaction->setStep(ExpenseDraftStep::CATEGORY_SEARCH, 'category_search', 'review');
        $interaction->beginCancel();

        $serializer = new ExpenseDraftSerializer();
        $payload = $serializer->serialize($draft, $interaction, 4, 2);
        $restoredDraft = $serializer->deserializeDraft($payload);
        $restoredInteraction = $serializer->deserializeInteractionState($payload);

        self::assertNotNull($restoredDraft);
        self::assertNotNull($restoredInteraction);
        self::assertTrue($draft->userId->equals($restoredDraft->userId));
        self::assertNotNull($restoredDraft->storeId);
        self::assertTrue($storeId->equals($restoredDraft->storeId));
        self::assertSame('125.50', $restoredDraft->amount);
        self::assertSame('125.50', $restoredDraft->categoryAllocations[0]->amount);
        self::assertSame(123, $restoredInteraction->telegramUserId);
        self::assertSame(456, $restoredInteraction->chatId);
        self::assertSame(ExpenseDraftStep::CANCEL_CONFIRM, $restoredInteraction->currentStep);
        self::assertSame(ExpenseDraftStep::CATEGORY_SEARCH, $restoredInteraction->cancelPreviousStep);
        self::assertSame('category_search', $restoredInteraction->cancelAwaitingInput);
        self::assertSame('review', $restoredInteraction->cancelReturnStep);
        self::assertSame('food', $restoredInteraction->categoryFlow->searchQuery);
        self::assertSame(789, $restoredInteraction->cardMessageId);
        self::assertSame(4, $restoredDraft->persistenceRevision);
        self::assertSame(2, $restoredInteraction->persistenceRevision);
    }

    public function testSerializerPersistsRateLookupTimezone(): void
    {
        $date = new DateTimeImmutable('2026-12-07', new \DateTimeZone('UTC'));
        $draft = ExpenseDraft::createNew(UserId::generate(), FamilyId::generate(), $date);
        $draft->setPurchaseDate($date);
        $draft->setConversionDraft(new ExpenseConversionDraft(
            sourceCurrency: CurrencyCode::fromString('PLN'),
            targetCurrency: CurrencyCode::fromString('USD'),
            purchaseDate: $date,
            requestedProvider: 'nbp',
            draftRevision: $draft->revision,
            lookupStatus: ExpenseConversionLookupStatus::LOOKING_UP,
            lookupIdempotencyKey: 'lookup-key',
            requestedTimezone: Timezone::fromString('Europe/Warsaw'),
            lookupAttempt: 2,
        ));

        $serializer = new ExpenseDraftSerializer();
        $payload = $serializer->serialize($draft, null, 0, null);
        $restoredDraft = $serializer->deserializeDraft($payload);

        self::assertNotNull($restoredDraft);
        self::assertSame('Europe/Warsaw', (string) $restoredDraft->conversionDraft?->requestedTimezone);
        self::assertSame(2, $restoredDraft->conversionDraft?->lookupAttempt);
    }

    public function testSerializerReadsLegacyFlatPayloadAndAllowsMissingInteraction(): void
    {
        $now = new DateTimeImmutable('2026-01-01T12:00:00+00:00');
        $legacy = [
            'status' => 'active',
            'user_id' => UserId::generate()->toRfc4122(),
            'family_id' => FamilyId::generate()->toRfc4122(),
            'telegram_user_id' => 123,
            'chat_id' => 456,
            'current_step' => 'store',
            'card_message_id' => 789,
            'card_revision' => 3,
            'category_allocations' => [],
            'idempotency_key' => 'legacy-key',
            'created_at' => $now->format(DateTimeImmutable::RFC3339),
            'updated_at' => $now->format(DateTimeImmutable::RFC3339),
            'expires_at' => $now->modify('+1 day')->format(DateTimeImmutable::RFC3339),
        ];
        $serializer = new ExpenseDraftSerializer();

        $draft = $serializer->deserializeDraft($legacy);
        $interaction = $serializer->deserializeInteractionState($legacy);

        self::assertNotNull($draft);
        self::assertSame('legacy-key', $draft->idempotencyKey);
        self::assertNotNull($interaction);
        self::assertSame(ExpenseDraftStep::STORE, $interaction->currentStep);
        self::assertSame(3, $interaction->cardRevision);
        self::assertTrue($interaction->isSynchronizedWithDraft($draft->updatedAt));
        self::assertNull($serializer->deserializeInteractionState([
            'draft' => $serializer->serialize($draft, null, 0, null)['draft'],
            'interaction' => null,
        ]));
    }

    public function testPendingSaveSnapshotRestoresUnknownDraftAfterRedisLoss(): void
    {
        $userId = UserId::generate();
        $familyId = FamilyId::generate();
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $attempt = ExpenseSaveAttempt::pending(
            ExpenseSaveAttemptId::generate(),
            $userId,
            $familyId,
            'save-key',
            new DateTimeImmutable('2026-11-29T10:00:00+00:00'),
            [
                'store_id' => $storeId->toRfc4122(),
                'amount' => '12.50',
                'currency' => 'PLN',
                'allocations' => [['category_id' => $categoryId->toRfc4122(), 'amount' => '12.50']],
                'purchase_date' => '2026-11-29',
            ],
        );

        $draft = ExpenseDraft::restoreFromSaveAttempt($attempt);

        self::assertSame(ExpenseDraftStatus::SAVE_UNKNOWN, $draft->status);
        self::assertSame('save-key', $draft->idempotencyKey);
        self::assertNotNull($draft->storeId);
        self::assertTrue($storeId->equals($draft->storeId));
        self::assertSame('12.50', $draft->amount);
        self::assertTrue($categoryId->equals($draft->categoryAllocations[0]->categoryId));
        self::assertSame('2026-11-29', $draft->purchaseDate?->format('Y-m-d'));
    }
}
