<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\CatalogSearchInterface;
use App\Catalog\Domain\Repository\CatalogRepositoryInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionStateRepository;
use App\Expense\Application\ExpenseAuthorizationService;
use App\Expense\Application\ExpenseDraftService;
use App\Expense\Domain\ExpenseDraft;
use App\Expense\Domain\ExpenseDraftStatus;
use App\Expense\Domain\ExpenseDraftStep;
use App\Expense\Domain\Repository\ExpenseDraftRepositoryInterface;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Catalog\CatalogFlowUtils;
use App\Presentation\Telegram\Flow\Catalog\CategoryEntryScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryCreationHandoff;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryCreationReturnContext as CategoryReturnContext;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class ExpenseCategoryCreationHandoffTest extends TestCase
{
    public function testPausesSplitDraftAndPersistsReturnContextInCatalogState(): void
    {
        [$context, $draft, $handoff] = $this->handoffFixture();

        $handoff->start($context, $draft, 'Fruit market');

        self::assertSame(ExpenseDraftStatus::PAUSED, $draft->status);
        self::assertSame(ExpenseDraftStep::SPLIT_PICK_CATEGORY, $draft->currentStep);
        self::assertSame('split_category_creation', $draft->returnStep);
    }

    /**
     * @return array{TelegramFamilyMemberContext, ExpenseDraft, ExpenseCategoryCreationHandoff}
     */
    private function handoffFixture(): array
    {
        $context = $this->createContext();
        $draft = ExpenseDraft::createNew(
            $context->user->getId(),
            $context->activeFamily->getId(),
            $context->telegramUserId,
            $context->chatId,
            new DateTimeImmutable()
        );
        $draft->setStep(ExpenseDraftStep::SPLIT_SEARCH, 'split_search');
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::once())->method('save')->with($draft);
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->expects(self::once())->method('assertMember');
        $service = new ExpenseDraftService($repository, $authorization);
        $stateRepository = $this->createStateRepository($context, $draft);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturn([
            'ok' => true,
            'result' => ['message_id' => 80],
        ]);
        $handoff = new ExpenseCategoryCreationHandoff(
            $service,
            $stateRepository,
            $this->categoryEntryScreen($telegram, $stateRepository),
            $this->translator()
        );

        return [$context, $draft, $handoff];
    }

    private function createStateRepository(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft
    ): UserInteractionStateRepository {
        $stateRepository = $this->createMock(UserInteractionStateRepository::class);
        $stateRepository->expects(self::once())->method('clear')->with($context->telegramUserId);
        $stateRepository->method('get')->willReturn(null);
        $stateRepository->expects(self::once())->method('set')->with(self::callback(
            static function (UserInteractionState $state) use ($draft): bool {
                $returnContext = CategoryReturnContext::fromArray($state->data['expense_return_context'] ?? []);
                self::assertSame('category_name', $state->step);
                self::assertNotNull($returnContext);
                self::assertSame(ExpenseDraftStep::SPLIT_PICK_CATEGORY, $returnContext->returnStep);
                self::assertSame($draft->idempotencyKey, $returnContext->draftToken);

                return true;
            }
        ));

        return $stateRepository;
    }

    private function categoryEntryScreen(
        TelegramApiClientInterface $telegram,
        UserInteractionStateRepository $stateRepository
    ): CategoryEntryScreen {
        $utils = new CatalogFlowUtils(
            $telegram,
            $stateRepository,
            $this->createMock(MessageBusDispatcherInterface::class),
            $this->translator()
        );

        return new CategoryEntryScreen(
            $utils,
            $this->createMock(CatalogRepositoryInterface::class),
            $this->createMock(CatalogSearchInterface::class),
            new MapExceptionToTranslatableMessage([])
        );
    }

    private function createContext(): TelegramFamilyMemberContext
    {
        $user = User::create(100, 'en');
        $userContext = new TelegramUserContext($user, 'en', 100, 111);
        $family = Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN')
        );

        return new TelegramFamilyMemberContext($userContext, $family);
    }

    private function translator(): Translator
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', dirname(__DIR__, 6) . '/translations/messages.en.yaml', 'en');

        return $translator;
    }
}
