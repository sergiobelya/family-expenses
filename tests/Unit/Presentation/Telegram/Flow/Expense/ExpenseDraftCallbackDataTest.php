<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Domain\ExpenseDraft;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ExpenseDraftCallbackData::class)]
final class ExpenseDraftCallbackDataTest extends TestCase
{
    public function testCategoryCallbackFitsTelegramLimitAndIsBoundToDraftRevisionAndCard(): void
    {
        $draft = ExpenseDraft::createNew(
            userId: UserId::generate(),
            familyId: FamilyId::generate(),
            telegramUserId: 123,
            chatId: 456,
            now: new DateTimeImmutable()
        );
        $draft->setCardMessage(789);
        $categoryId = CategoryId::fromString(Uuid::v4()->toRfc4122());
        $callbackData = new ExpenseDraftCallbackData();
        $callback = $callbackData->forCategory($draft, $categoryId);
        $parsed = $callbackData->parse($callback);

        self::assertLessThanOrEqual(64, strlen($callback));
        self::assertNotNull($parsed);
        self::assertSame($categoryId->toRfc4122(), $callbackData->categoryIdFromAction($parsed['action'])?->toRfc4122());
        self::assertTrue($callbackData->matchesDraft($parsed, $draft, $this->callbackUpdate($callback, 789)));
        self::assertFalse($callbackData->matchesDraft($parsed, $draft, $this->callbackUpdate($callback, 790)));

        $draft->setAmount('12.50', 'PLN');

        self::assertFalse($callbackData->matchesDraft($parsed, $draft, $this->callbackUpdate($callback, 789)));
    }

    private function callbackUpdate(string $callback, int $messageId): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'callback',
                'data' => $callback,
                'from' => ['id' => 123],
                'message' => ['message_id' => $messageId, 'chat' => ['id' => 456]],
            ],
        ]);
    }
}
