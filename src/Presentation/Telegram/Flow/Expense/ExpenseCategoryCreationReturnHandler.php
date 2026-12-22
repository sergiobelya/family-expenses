<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyContextFlowHandlerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class ExpenseCategoryCreationReturnHandler implements FamilyContextFlowHandlerInterface
{
    public function __construct(
        private ExpenseCategoryCreationReturn $categoryReturn,
        private UserInteractionStateRepositoryInterface $stateRepository,
        private TelegramApiClientInterface $telegramClient,
    ) {}

    #[\Override]
    public function supports(TelegramUpdate $update, TelegramUserContext $context, ?UserInteractionState $state = null): bool
    {
        return str_starts_with(
            $update->callbackData ?? '',
            CallbackActions::CATALOG_RETURN_CATEGORY_PREFIX,
        );
    }

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $state = null,
    ): void {
        if ($update->callbackQueryId !== null) {
            $this->telegramClient->answerCallbackQuery($update->callbackQueryId);
        }

        $returnContextData = $state?->data['expense_return_context'] ?? null;
        $returnContext = is_array($returnContextData)
            ? ExpenseCategoryCreationReturnContext::fromArray($returnContextData)
            : null;
        $categoryId = $state?->data['category_id'] ?? null;
        $callbackCategoryId = $this->categoryIdFromCallback($update->callbackData ?? '');
        if (!is_string($categoryId) || $callbackCategoryId !== $categoryId) {
            $this->categoryReturn->handle($context, null, null);
            return;
        }
        $this->categoryReturn->handle(
            $context,
            $returnContext,
            $categoryId,
        );

        $this->clearOwnedReturnState($context, $returnContext);
    }

    private function clearOwnedReturnState(
        TelegramFamilyMemberContext $context,
        ?ExpenseCategoryCreationReturnContext $returnContext,
    ): void {
        if ($returnContext?->matches($context)) {
            $this->stateRepository->clear($context->telegramUserId);
        }
    }

    private function categoryIdFromCallback(string $callbackData): ?string
    {
        $encodedId = substr($callbackData, strlen(CallbackActions::CATALOG_RETURN_CATEGORY_PREFIX));
        $encodedId .= str_repeat('=', (4 - strlen($encodedId) % 4) % 4);
        $binaryId = base64_decode(strtr($encodedId, '-_', '+/'), true);
        if ($binaryId === false || strlen($binaryId) !== 16) {
            return null;
        }

        return Uuid::fromBinary($binaryId)->toRfc4122();
    }
}
