<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditAllocation;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditCallbackData;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditSession;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseEditView;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use DateTimeImmutable;

#[CoversClass(ExpenseEditCallbackData::class)]
final class ExpenseEditCallbackDataTest extends TestCase
{
    public function testCategoryAndStoreSelectionCallbacksRoundTripCompactIds(): void
    {
        $parser = new ExpenseEditCallbackData();
        $session = $this->session();
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();

        $storeCallback = $parser->parse($parser->forStore($session, $storeId));
        $categoryCallback = $parser->parse($parser->forCategory($session, 0, $categoryId));

        self::assertNotNull($storeCallback);
        self::assertTrue($session->revision === $storeCallback['revision']);
        $parsedStoreId = $parser->storeId($storeCallback['action']);
        self::assertNotNull($parsedStoreId);
        self::assertTrue($storeId->equals($parsedStoreId));
        self::assertNotNull($categoryCallback);
        $category = $parser->category($categoryCallback['action']);
        self::assertNotNull($category);
        self::assertSame(0, $category['index']);
        self::assertTrue($categoryId->equals($category['id']));
    }

    public function testRejectsStaleRevisionAndMalformedCallback(): void
    {
        $parser = new ExpenseEditCallbackData();
        $session = $this->session();
        $callback = $parser->parse($parser->forSession($session, 'save'));

        self::assertNotNull($callback);
        self::assertTrue($parser->matches($callback, $session));
        self::assertFalse($parser->matches($callback, $session->transition(ExpenseEditView::REVIEW)));
        self::assertNull($parser->parse('eh:x:not-a-token:0:save'));
        self::assertNull($parser->parse(str_repeat('x', 65)));
    }

    private function session(): ExpenseEditSession
    {
        return new ExpenseEditSession(
            token: 'abcdef123456abcdef123456',
            expenseId: ExpenseId::generate(),
            storeId: StoreId::generate(),
            storeName: 'Market',
            amount: '20.00',
            currency: 'EUR',
            purchaseDate: new DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            allocations: [new ExpenseEditAllocation(CategoryId::generate(), 'Groceries', '20.00')],
        );
    }
}
