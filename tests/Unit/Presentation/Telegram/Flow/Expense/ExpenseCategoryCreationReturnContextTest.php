<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryCreationReturnContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpenseCategoryCreationReturnContext::class)]
final class ExpenseCategoryCreationReturnContextTest extends TestCase
{
    public function testReturnContextRoundTripsThroughInteractionState(): void
    {
        $context = new ExpenseCategoryCreationReturnContext(
            UserId::generate(),
            FamilyId::generate(),
            101,
            202,
            'draft-token',
            ExpenseDraftStep::SPLIT_PICK_CATEGORY,
            'Draft paused',
        );

        $restored = ExpenseCategoryCreationReturnContext::fromArray($context->toArray());

        self::assertNotNull($restored);
        self::assertSame($context->toArray(), $restored->toArray());
    }

    public function testReturnContextRejectsMismatchedMarker(): void
    {
        $payload = [
            'user_id' => UserId::generate()->toRfc4122(),
            'family_id' => FamilyId::generate()->toRfc4122(),
            'telegram_user_id' => 101,
            'chat_id' => 202,
            'draft_token' => 'draft-token',
            'return_step' => ExpenseDraftStep::CATEGORY->value,
            'return_marker' => 'split_category_creation',
            'pause_message' => 'Draft paused',
        ];

        self::assertNull(ExpenseCategoryCreationReturnContext::fromArray($payload));
    }
}
