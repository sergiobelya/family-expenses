<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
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
use App\Presentation\Telegram\Flow\Expense\AddExpenseStepRouter;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryCreationReturn;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryCreationReturnContext;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCard;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class ExpenseCategoryCreationReturnTest extends TestCase
{
    public function testCreatedCategoryReturnsPausedDraftToReview(): void
    {
        $context = $this->createContext();
        $category = Category::create($context->activeFamily->getId(), 'Food', $context->user->getId());
        $draft = $this->pausedDraft($context, ExpenseDraftStep::CATEGORY, 'category_creation');
        $draft->setAmount('12.50', 'PLN');
        $draft->setStep(ExpenseDraftStep::CATEGORY, null, 'category_creation');
        $draft->setStatus(ExpenseDraftStatus::PAUSED);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft);
        $repository->expects(self::exactly(2))->method('save')->with($draft);
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->method('assertMember');
        $service = new ExpenseDraftService($repository, $authorization);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageText')->willReturn(['ok' => true]);
        $categoryReturn = $this->categoryReturn($telegram, $service, $this->dispatcher([$category]));

        $categoryReturn->handle($context, $this->returnContext($context, $draft, ExpenseDraftStep::CATEGORY), (string) $category->getId());

        self::assertSame(ExpenseDraftStatus::ACTIVE, $draft->status);
        self::assertSame(ExpenseDraftStep::REVIEW, $draft->currentStep);
        self::assertSame($category->getId()->toRfc4122(), $draft->categoryAllocations[0]->categoryId->toRfc4122());
    }

    public function testExpiredPausedDraftIsRemovedAndShownAsExpired(): void
    {
        $context = $this->createContext();
        $draft = ExpenseDraft::createNew(
            $context->user->getId(),
            $context->activeFamily->getId(),
            $context->telegramUserId,
            $context->chatId,
            new DateTimeImmutable('-2 days')
        );
        $draft->setStep(ExpenseDraftStep::CATEGORY, null, 'category_creation');
        $draft->setStatus(ExpenseDraftStatus::PAUSED);
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->method('find')->willReturn($draft);
        $repository->expects(self::once())->method('remove')->with($context->user->getId(), $context->activeFamily->getId());
        $authorization = $this->createMock(ExpenseAuthorizationService::class);
        $authorization->method('assertMember');
        $service = new ExpenseDraftService($repository, $authorization);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturn([
            'ok' => true,
            'result' => ['message_id' => 80],
        ]);
        $categoryReturn = $this->categoryReturn($telegram, $service, $this->dispatcher([]));

        $categoryReturn->handle($context, $this->returnContext($context, $draft, ExpenseDraftStep::CATEGORY), null);

        self::assertSame(ExpenseDraftStatus::PAUSED, $draft->status);
    }

    public function testMismatchedReturnContextIsRejectedWithoutReadingDraft(): void
    {
        $context = $this->createContext();
        $repository = $this->createMock(ExpenseDraftRepositoryInterface::class);
        $repository->expects(self::never())->method('find');
        $service = new ExpenseDraftService($repository, $this->createMock(ExpenseAuthorizationService::class));
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturn(['ok' => true]);
        $categoryReturn = $this->categoryReturn($telegram, $service, $this->dispatcher([]));
        $returnContext = new ExpenseCategoryCreationReturnContext(
            $context->user->getId(),
            FamilyId::generate(),
            $context->telegramUserId,
            $context->chatId,
            'draft-token',
            ExpenseDraftStep::CATEGORY,
            'paused'
        );

        $categoryReturn->handle($context, $returnContext, null);
    }

    /**
     * @param list<Category> $categories
     */
    private function dispatcher(array $categories): MessageBusDispatcherInterface
    {
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->method('dispatchQuery')->willReturnCallback(
            static fn (object $query): array => $query instanceof ListCategoriesQuery ? $categories : []
        );

        return $dispatcher;
    }

    private function categoryReturn(
        TelegramApiClientInterface $telegram,
        ExpenseDraftService $service,
        MessageBusDispatcherInterface $dispatcher
    ): ExpenseCategoryCreationReturn {
        $translator = $this->translator();
        $formatter = new MoneyAmountFormatter();
        $draftScreen = new ExpenseDraftScreen(
            new ExpenseCardRenderer($telegram, $translator, $formatter),
            new ExpenseDraftCallbackData(),
            $telegram,
            $translator,
            $dispatcher,
            $formatter
        );

        return new ExpenseCategoryCreationReturn(
            $service,
            $dispatcher,
            new ExpenseDraftCard($draftScreen, new AddExpenseStepRouter([]), $service),
            $draftScreen,
            $telegram,
            $translator
        );
    }

    private function pausedDraft(
        TelegramFamilyMemberContext $context,
        ExpenseDraftStep $step,
        string $returnMarker
    ): ExpenseDraft {
        $draft = ExpenseDraft::createNew(
            $context->user->getId(),
            $context->activeFamily->getId(),
            $context->telegramUserId,
            $context->chatId,
            new DateTimeImmutable()
        );
        $draft->setStep($step, null, $returnMarker);
        $draft->setStatus(ExpenseDraftStatus::PAUSED);
        $draft->setCardMessage(51);

        return $draft;
    }

    private function returnContext(
        TelegramFamilyMemberContext $context,
        ExpenseDraft $draft,
        ExpenseDraftStep $step
    ): ExpenseCategoryCreationReturnContext {
        return new ExpenseCategoryCreationReturnContext(
            $context->user->getId(),
            $context->activeFamily->getId(),
            $context->telegramUserId,
            $context->chatId,
            $draft->idempotencyKey,
            $step,
            'paused'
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
