<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Expense\Application\Query\ExpenseHistoryFilters;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryInteractionState;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryView;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditAllocation;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSession;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditView;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseHistoryInteractionStateSerializer::class)]
final class ExpenseHistoryInteractionStateSerializerTest extends TestCase
{
    public function testRoundTripsFiltersAndSelectorState(): void
    {
        $familyId = FamilyId::generate();
        $storeIds = [StoreId::generate(), StoreId::generate()];
        $categoryIds = [CategoryId::generate(), CategoryId::generate()];
        $expenseId = ExpenseId::generate();
        $filters = new ExpenseHistoryFilters(
            storeIds: $storeIds,
            categoryIds: $categoryIds,
            purchaseDateFrom: new \DateTimeImmutable('2024-06-05T00:00:00+02:00'),
            purchaseDateTo: new \DateTimeImmutable('2024-06-07T23:59:59+02:00'),
            amountFromMinorUnits: '1250',
            amountToMinorUnits: '5000',
            currency: 'EUR',
        );
        $editingFilters = new ExpenseHistoryFilters(categoryIds: [CategoryId::generate()]);
        $state = new ExpenseHistoryInteractionState(
            familyId: $familyId,
            chatId: 111,
            cardMessageId: 501,
            pageNumber: 2,
            pageSize: 8,
            previousCursor: 'previous',
            nextCursor: 'next',
            expenseIds: [$expenseId],
            filters: $filters,
            currentCursor: 'current',
            view: ExpenseHistoryView::STORE_SELECTOR,
            editingFilters: $editingFilters,
            selectorPage: 1,
            selectorOptionIds: [$storeIds[0]->toRfc4122()],
            editingCurrency: 'EUR',
        );

        $restored = ExpenseHistoryInteractionState::fromUserState($state->toUserState(123456));

        self::assertNotNull($restored);
        self::assertSame(ExpenseHistoryView::STORE_SELECTOR, $restored->view);
        self::assertTrue($familyId->equals($restored->familyId));
        self::assertSame(2, $restored->pageNumber);
        self::assertSame('current', $restored->currentCursor);
        self::assertTrue($expenseId->equals($restored->expenseIds[0]));
        self::assertSame(
            array_map(static fn(StoreId $id): string => $id->toRfc4122(), $storeIds),
            array_map(static fn(StoreId $id): string => $id->toRfc4122(), $restored->filters->storeIds),
        );
        self::assertSame(
            array_map(static fn(CategoryId $id): string => $id->toRfc4122(), $categoryIds),
            array_map(static fn(CategoryId $id): string => $id->toRfc4122(), $restored->filters->categoryIds),
        );
        self::assertSame('2024-06-05T00:00:00+02:00', $restored->filters->purchaseDateFrom?->format('c'));
        self::assertSame('1250', $restored->filters->amountFromMinorUnits);
        self::assertSame('EUR', $restored->filters->currency);
        $restoredEditingFilters = $restored->editingFilters;
        self::assertNotNull($restoredEditingFilters);
        self::assertSame(
            $editingFilters->categoryIds[0]->toRfc4122(),
            $restoredEditingFilters->categoryIds[0]->toRfc4122(),
        );
        self::assertSame([$storeIds[0]->toRfc4122()], $restored->selectorOptionIds);
        self::assertSame(1, $restored->selectorPage);
        self::assertSame('EUR', $restored->editingCurrency);
    }

    public function testRoundTripsEditSessionWithoutLosingHistoryPage(): void
    {
        $familyId = FamilyId::generate();
        $expenseId = ExpenseId::generate();
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: $expenseId,
            storeId: $storeId,
            storeName: 'Market',
            amount: '42.50',
            currency: 'EUR',
            purchaseDate: new \DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            allocations: [new ExpenseEditAllocation($categoryId, 'Groceries', '42.50')],
            view: ExpenseEditView::ALLOCATION_AMOUNT,
            revision: 4,
            allocationIndex: 0,
        );
        $state = new ExpenseHistoryInteractionState(
            familyId: $familyId,
            chatId: 111,
            cardMessageId: 501,
            pageNumber: 2,
            pageSize: 8,
            previousCursor: 'previous',
            nextCursor: 'next',
            expenseIds: [$expenseId],
            filters: new ExpenseHistoryFilters(categoryIds: [$categoryId]),
            currentCursor: 'current',
            editSession: $session,
        );

        $restored = ExpenseHistoryInteractionState::fromUserState($state->toUserState(123456));

        self::assertNotNull($restored);
        self::assertSame(ExpenseHistoryView::PAGE, $restored->view);
        self::assertSame(2, $restored->pageNumber);
        self::assertSame('current', $restored->currentCursor);
        self::assertSame([$categoryId->toRfc4122()], array_map(
            static fn(CategoryId $id): string => $id->toRfc4122(),
            $restored->filters->categoryIds,
        ));
        self::assertNotNull($restored->editSession);
        self::assertTrue($expenseId->equals($restored->editSession->expenseId));
        self::assertSame(ExpenseEditView::ALLOCATION_AMOUNT, $restored->editSession->view);
        self::assertSame('42.50', $restored->editSession->allocations[0]->amount);
    }

    public function testRoundTripsDeleteConfirmationAndHistoryContext(): void
    {
        $familyId = FamilyId::generate();
        $expenseId = ExpenseId::generate();
        $storeId = StoreId::generate();
        $filters = new ExpenseHistoryFilters(storeIds: [$storeId]);
        $state = new ExpenseHistoryInteractionState(
            familyId: $familyId,
            chatId: 111,
            cardMessageId: 501,
            pageNumber: 2,
            pageSize: 8,
            previousCursor: 'previous',
            nextCursor: 'next',
            expenseIds: [$expenseId],
            filters: $filters,
            currentCursor: 'current',
        )->withDeleteConfirmation($expenseId);

        $restored = ExpenseHistoryInteractionState::fromUserState($state->toUserState(123456));

        self::assertNotNull($restored);
        self::assertSame(ExpenseHistoryView::DELETE_CONFIRMATION, $restored->view);
        self::assertTrue($familyId->equals($restored->familyId));
        self::assertNotNull($restored->pendingDeleteExpenseId);
        self::assertTrue($expenseId->equals($restored->pendingDeleteExpenseId));
        self::assertSame('current', $restored->currentCursor);
        self::assertEquals([$storeId], $restored->filters->storeIds);
    }

    public function testRejectsEditSessionPointingAtANonexistentAllocation(): void
    {
        $familyId = FamilyId::generate();
        $expenseId = ExpenseId::generate();
        $session = new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: $expenseId,
            storeId: StoreId::generate(),
            storeName: 'Market',
            amount: '20.00',
            currency: 'EUR',
            purchaseDate: new \DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            allocations: [new ExpenseEditAllocation(CategoryId::generate(), 'Groceries', '20.00')],
            view: ExpenseEditView::ALLOCATION_AMOUNT,
            allocationIndex: 0,
        );
        $state = new ExpenseHistoryInteractionState(
            familyId: $familyId,
            chatId: 111,
            cardMessageId: 501,
            pageNumber: 1,
            pageSize: 8,
            previousCursor: null,
            nextCursor: null,
            expenseIds: [$expenseId],
            filters: new ExpenseHistoryFilters(),
            editSession: $session,
        );
        $serialized = $state->toUserState(123456);
        $data = $serialized->data;
        $data['edit_session']['allocation_index'] = 7;
        $invalid = new UserInteractionState(
            telegramUserId: $serialized->telegramUserId,
            flow: $serialized->flow,
            step: $serialized->step,
            data: $data,
            updatedAt: $serialized->updatedAt,
        );

        self::assertNull(ExpenseHistoryInteractionState::fromUserState($invalid));
    }

    public function testRestoresLegacyPagePayloadWithDefaultsForNewFields(): void
    {
        $familyId = FamilyId::generate();
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $userState = new UserInteractionState(123456, ExpenseHistoryInteractionState::FLOW, ExpenseHistoryView::PAGE->value, [
            'family_id' => $familyId->toRfc4122(),
            'chat_id' => 111,
            'card_message_id' => 501,
            'page_number' => 1,
            'page_size' => 8,
            'previous_cursor' => null,
            'next_cursor' => null,
            'expense_ids' => [],
            'filters' => [
                'store_id' => $storeId->toRfc4122(),
                'category_id' => $categoryId->toRfc4122(),
                'purchase_date_from' => null,
                'purchase_date_to' => null,
                'amount_from_minor_units' => null,
                'amount_to_minor_units' => null,
                'currency' => null,
            ],
        ]);

        $restored = ExpenseHistoryInteractionState::fromUserState($userState);

        self::assertNotNull($restored);
        self::assertSame(ExpenseHistoryView::PAGE, $restored->view);
        self::assertTrue($storeId->equals($restored->filters->storeIds[0]));
        self::assertTrue($categoryId->equals($restored->filters->categoryIds[0]));
        self::assertNull($restored->editingFilters);
        self::assertNull($restored->currentCursor);
        self::assertSame(0, $restored->selectorPage);
        self::assertSame([], $restored->selectorOptionIds);
        self::assertNull($restored->editingCurrency);
    }

    public function testRejectsMalformedFilterPayload(): void
    {
        $userState = new UserInteractionState(123456, ExpenseHistoryInteractionState::FLOW, ExpenseHistoryView::PAGE->value, [
            'family_id' => FamilyId::generate()->toRfc4122(),
            'chat_id' => 111,
            'card_message_id' => 501,
            'page_number' => 1,
            'page_size' => 8,
            'previous_cursor' => null,
            'next_cursor' => null,
            'expense_ids' => [],
            'filters' => ['store_id' => 123],
        ]);

        self::assertNull(ExpenseHistoryInteractionState::fromUserState($userState));
    }
}
