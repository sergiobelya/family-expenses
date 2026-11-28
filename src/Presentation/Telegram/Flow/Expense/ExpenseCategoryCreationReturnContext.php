<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Domain\ExpenseDraftStep;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseCategoryCreationReturnContext
{
    public function __construct(
        public UserId $userId,
        public FamilyId $familyId,
        public int $telegramUserId,
        public int $chatId,
        public string $draftToken,
        public ExpenseDraftStep $returnStep,
        public string $pauseMessage,
    ) {
        if (!in_array($returnStep, [ExpenseDraftStep::CATEGORY, ExpenseDraftStep::SPLIT_PICK_CATEGORY], true)) {
            throw new \InvalidArgumentException('Unsupported expense category return step.');
        }
    }

    public function matches(TelegramFamilyMemberContext $context): bool
    {
        return $this->userId->equals($context->user->getId())
            && $this->familyId->equals($context->activeFamily->getId())
            && $this->telegramUserId === $context->telegramUserId
            && $this->chatId === $context->chatId;
    }

    public function returnMarker(): string
    {
        return $this->returnStep === ExpenseDraftStep::CATEGORY
            ? 'category_creation'
            : 'split_category_creation';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'user_id' => $this->userId->toRfc4122(),
            'family_id' => $this->familyId->toRfc4122(),
            'telegram_user_id' => $this->telegramUserId,
            'chat_id' => $this->chatId,
            'draft_token' => $this->draftToken,
            'return_step' => $this->returnStep->value,
            'return_marker' => $this->returnMarker(),
            'pause_message' => $this->pauseMessage,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        if (!self::hasRequiredFields($data)) {
            return null;
        }

        $returnStep = self::parseReturnStep($data['return_step']);
        if ($returnStep === null) {
            return null;
        }

        try {
            $context = new self(
                UserId::fromString($data['user_id']),
                FamilyId::fromString($data['family_id']),
                $data['telegram_user_id'],
                $data['chat_id'],
                $data['draft_token'],
                $returnStep,
                $data['pause_message'],
            );
        } catch (\InvalidArgumentException) {
            return null;
        }

        return ($data['return_marker'] ?? null) === $context->returnMarker() ? $context : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function hasRequiredFields(array $data): bool
    {
        return is_string($data['user_id'] ?? null)
            && is_string($data['family_id'] ?? null)
            && is_int($data['telegram_user_id'] ?? null)
            && is_int($data['chat_id'] ?? null)
            && is_string($data['draft_token'] ?? null)
            && is_string($data['return_step'] ?? null)
            && is_string($data['pause_message'] ?? null);
    }

    private static function parseReturnStep(string $value): ?ExpenseDraftStep
    {
        $returnStep = ExpenseDraftStep::tryFrom($value);

        return in_array($returnStep, [ExpenseDraftStep::CATEGORY, ExpenseDraftStep::SPLIT_PICK_CATEGORY], true)
            ? $returnStep
            : null;
    }
}
