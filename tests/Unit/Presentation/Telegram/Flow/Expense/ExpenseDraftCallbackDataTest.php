<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftSession;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Family\Application\Query\FamilySettingsView;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ExpenseDraftCallbackData::class)]
final class ExpenseDraftCallbackDataTest extends TestCase
{
    public function testCategoryCallbackFitsTelegramLimitAndIsBoundToDraftRevisionAndCard(): void
    {
        $user = User::create(123, 'en');
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123, 456),
            FamilySettingsView::fromFamily(Family::create(
                'Test',
                Timezone::fromString('UTC'),
                CurrencyCode::fromString('PLN'),
                CurrencyCode::fromString('PLN'),
            )),
        );
        $draft = ExpenseDraftSession::createNew($context, ExpenseDraftStep::CATEGORY);
        $draft->interaction->setCardMessage(789);
        $categoryId = CategoryId::fromString(Uuid::v4()->toRfc4122());
        $callbackData = new ExpenseDraftCallbackData();
        $callback = $callbackData->forCategory($draft, $categoryId);
        $parsed = $callbackData->parse($callback);

        self::assertLessThanOrEqual(64, strlen($callback));
        self::assertNotNull($parsed);
        self::assertSame($categoryId->toRfc4122(), $callbackData->categoryIdFromAction($parsed['action'])?->toRfc4122());
        self::assertTrue($callbackData->matchesDraftSession($parsed, $draft, $this->callbackUpdate($callback, 789)));
        self::assertFalse($callbackData->matchesDraftSession($parsed, $draft, $this->callbackUpdate($callback, 790)));

        $draft->draft->setAmount('12.50', 'PLN');
        $draft->interaction->invalidateCallbacks();

        self::assertFalse($callbackData->matchesDraftSession($parsed, $draft, $this->callbackUpdate($callback, 789)));
    }

    public function testCallbackDoesNotMatchWhenNoCardIsAnchored(): void
    {
        $user = User::create(123, 'en');
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123, 456),
            FamilySettingsView::fromFamily(Family::create(
                'Test',
                Timezone::fromString('UTC'),
                CurrencyCode::fromString('PLN'),
                CurrencyCode::fromString('PLN'),
            )),
        );
        $draft = ExpenseDraftSession::createNew($context, ExpenseDraftStep::CATEGORY);
        $callbackData = new ExpenseDraftCallbackData();
        $callback = $callbackData->forCategory($draft, CategoryId::fromString(Uuid::v4()->toRfc4122()));
        $parsed = $callbackData->parse($callback);

        self::assertNotNull($parsed);
        self::assertFalse($callbackData->matchesDraftSession($parsed, $draft, $this->callbackUpdate($callback, 789)));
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
