<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Expense\Application\Draft\ExpenseDraftRepositoryInterface;
use App\Expense\Application\Draft\ExpenseDraftStatus;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Domain\Repository\ExpenseSaveAttemptRepositoryInterface;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionState;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftInteractionStateRepositoryInterface;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftSession;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Presentation\Telegram\Flow\Expense\ExpenseStoreCreationReturnObserver;
use PHPUnit\Framework\TestCase;
use DateTimeImmutable;

final class ExpenseStoreCreationReturnObserverTest extends TestCase
{
    public function testRemembersCreatedStoreForTheMatchingPausedDraft(): void
    {
        $context = $this->createContext();
        $session = ExpenseDraftSession::createNew($context);
        $session->interaction->setStep(ExpenseDraftStep::STORE, null, 'store');
        $session->draft->setStatus(ExpenseDraftStatus::PAUSED);
        $session->interaction->synchronizeWithDraft($session->draft->updatedAt);
        $storeId = StoreId::generate();
        $categoryId = CategoryId::generate();
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('find')
            ->with($context->user->getId(), $context->activeFamily->familyId)
            ->willReturn($session->draft);
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())
            ->method('assertMember')
            ->with($context->activeFamily->familyId, $context->user->getId());
        $draftService = new ExpenseDraftService(
            $repository,
            $authorization,
            $this->createMock(ExpenseSaveAttemptRepositoryInterface::class),
        );
        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $interactionRepository->expects(self::once())
            ->method('findInteractionState')
            ->with($context->user->getId(), $context->activeFamily->familyId)
            ->willReturn($session->interaction);
        $interactionRepository->expects(self::once())
            ->method('saveInteractionState')
            ->with(
                $session->draft,
                self::callback(static function (ExpenseDraftInteractionState $state) use ($storeId, $categoryId): bool {
                    return $state->pendingCreatedStoreId?->equals($storeId) === true
                        && $state->pendingCreatedStoreDefaultCategoryId?->equals($categoryId) === true;
                }),
            );
        $observer = new ExpenseStoreCreationReturnObserver($draftService, $interactionRepository);

        $observer->onStoreCreated(
            $context,
            $this->returnContext($context, $session->draft->idempotencyKey),
            $storeId,
            $categoryId,
        );

        self::assertEquals($storeId, $session->interaction->pendingCreatedStoreId);
        self::assertEquals($categoryId, $session->interaction->pendingCreatedStoreDefaultCategoryId);
        self::assertTrue($session->interaction->isSynchronizedWithDraft($session->draft->updatedAt));
    }

    public function testIgnoresReturnContextForAnotherChat(): void
    {
        $context = $this->createContext();
        $draftRepository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $draftRepository->expects(self::never())->method('find');
        $interactionRepository = $this->createMock(ExpenseDraftInteractionStateRepositoryInterface::class);
        $interactionRepository->expects(self::never())->method('findInteractionState');
        $observer = new ExpenseStoreCreationReturnObserver(
            new ExpenseDraftService(
                $draftRepository,
                $this->createMock(ExpenseAuthorizationService::class),
                $this->createMock(ExpenseSaveAttemptRepositoryInterface::class),
            ),
            $interactionRepository,
        );
        $returnContext = $this->returnContext($context, 'draft-token');
        $returnContext['chat_id'] = 999;

        $observer->onStoreCreated($context, $returnContext, StoreId::generate(), null);
    }

    private function createContext(): TelegramFamilyMemberContext
    {
        $user = new User(123456);
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );

        return new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
    }

    /** @return array<string, mixed> */
    private function returnContext(TelegramFamilyMemberContext $context, string $draftToken): array
    {
        return [
            'user_id' => (string) $context->user->getId(),
            'family_id' => (string) $context->activeFamily->familyId,
            'telegram_user_id' => $context->telegramUserId,
            'chat_id' => $context->chatId,
            'draft_token' => $draftToken,
            'return_step' => 'amount',
        ];
    }
}
