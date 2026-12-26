<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\GetStoreQuery;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Catalog\Domain\Entity\Store;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseStoreReturn
{
    public function __construct(
        private ExpenseDraftService $draftService,
        private ExpenseDraftInteractionStateRepositoryInterface $interactionStateRepository,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private ExpenseDraftCard $draftCard,
        private ExpenseDraftScreen $draftScreen,
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
    ) {}

    /** @param array<string, mixed>|null $returnContext */
    public function handle(
        TelegramFamilyMemberContext $context,
        ?array $returnContext,
        ?string $storeIdValue,
    ): void {
        if (!$this->returnContextMatches($context, $returnContext)) {
            $this->showStaleMessage($context);
            return;
        }

        $draft = $this->draftService->findDraft(
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $interaction = $this->interactionStateRepository->findInteractionState(
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        if (
            $draft === null
            || $interaction === null
            || $draft->status !== ExpenseDraftStatus::PAUSED
            || !$interaction->isSynchronizedWithDraft($draft->updatedAt)
            || $interaction->currentStep !== ExpenseDraftStep::STORE
            || $interaction->returnStep !== 'store'
            || !hash_equals($draft->idempotencyKey, (string) ($returnContext['draft_token'] ?? ''))
            || $interaction->telegramUserId !== $context->telegramUserId
            || $interaction->chatId !== $context->chatId
        ) {
            $this->showStaleMessage($context);
            return;
        }

        if ($draft->isExpired()) {
            $this->draftService->removeDraft(
                $context->user->getId(),
                $context->activeFamily->familyId,
                $draft->persistenceRevision,
            );
            $this->draftScreen->showExpired($context, null, null, null);
            return;
        }

        if ($storeIdValue === null || !Uuid::isValid($storeIdValue)) {
            $this->showStaleMessage($context);
            return;
        }

        /** @var Store|null $store */
        $store = $this->messageBusDispatcher->dispatchQuery(new GetStoreQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            StoreId::fromString($storeIdValue),
        ));
        if ($store === null) {
            $this->draftService->resumeDraft(
                $draft,
                $context->user->getId(),
                $context->activeFamily->familyId,
            );
            $interaction->clearPendingCreatedStore();
            $interaction->setStep(ExpenseDraftStep::STORE);
            $this->draftCard->render(
                $context,
                new ExpenseDraftSession($draft, $interaction),
                $interaction->cardMessageId,
                'expense.add.store.unavailable_generic',
            );
            return;
        }

        $this->draftService->resumeDraft(
            $draft,
            $context->user->getId(),
            $context->activeFamily->familyId,
        );
        $draft->setStore($store->getId(), $store->getDefaultCategoryId());
        $interaction->clearPendingCreatedStore();
        $interaction->setStep(
            ExpenseDraftStep::tryFrom((string) ($returnContext['return_step'] ?? '')) ?? ExpenseDraftStep::AMOUNT,
            'amount',
        );
        $this->draftCard->reanchor($context, new ExpenseDraftSession($draft, $interaction));
    }

    /** @param array<string, mixed>|null $returnContext */
    private function returnContextMatches(TelegramFamilyMemberContext $context, ?array $returnContext): bool
    {
        return $returnContext !== null
            && ($returnContext['user_id'] ?? null) === (string) $context->user->getId()
            && ($returnContext['family_id'] ?? null) === (string) $context->activeFamily->familyId
            && ($returnContext['telegram_user_id'] ?? null) === $context->telegramUserId
            && ($returnContext['chat_id'] ?? null) === $context->chatId
            && is_string($returnContext['draft_token'] ?? null)
            && ($returnContext['return_step'] ?? null) === 'amount';
    }

    private function showStaleMessage(TelegramFamilyMemberContext $context): void
    {
        $this->telegramClient->sendMessage(
            $context->chatId,
            $this->translator->trans('expense.add.callback.stale', [], null, $context->language),
        );
    }
}
