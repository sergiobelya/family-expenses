<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Catalog;

use App\Catalog\Application\Command\CreateStoreCommand;
use App\Catalog\Application\Command\RenameStoreCommand;
use App\Catalog\Application\Query\FindStoreNameConflictQuery;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\ValueObject\StoreName;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Catalog\CatalogFlowUtils;
use App\Presentation\Telegram\Flow\Catalog\StoreNameInputHandler;
use App\Presentation\Telegram\Flow\Catalog\StoreCreationReturnObserverInterface;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class StoreNameInputHandlerTest extends TestCase
{
    public function testCreatedStoreIsReportedToExpenseReturnObserver(): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $user = new User(123456);
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
        $name = 'Apteka Galla';
        $createdStore = Store::create($family->getId(), StoreName::fromString($name), $user->getId());
        $returnContext = [
            'user_id' => (string) $user->getId(),
            'family_id' => (string) $family->getId(),
            'telegram_user_id' => 123456,
            'chat_id' => 111,
            'draft_token' => 'draft-token',
            'return_step' => 'amount',
        ];
        $commandBus = $this->createMock(MessageBusDispatcherInterface::class);
        $commandBus->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::isInstanceOf(FindStoreNameConflictQuery::class))
            ->willReturn(null);
        $commandBus->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::isInstanceOf(CreateStoreCommand::class))
            ->willReturn($createdStore);
        $observer = $this->createMock(StoreCreationReturnObserverInterface::class);
        $observer->expects(self::once())
            ->method('onStoreCreated')
            ->with($context, $returnContext, $createdStore->getId(), null);
        $utils = new CatalogFlowUtils(
            $this->createMock(TelegramApiClientInterface::class),
            $this->createMock(UserInteractionStateRepositoryInterface::class),
            $commandBus,
            $this->createMock(TranslatorInterface::class),
        );
        $handler = new StoreNameInputHandler(
            $utils,
            new MapExceptionToTranslatableMessage([]),
            'catalog:list:store',
            $observer,
        );

        $handler->process(
            $context,
            ['type' => 'store', 'operation' => 'create', 'value' => $name, 'expense_return_context' => $returnContext],
            $name,
            static function (): void {},
            static function (): void {},
            true,
        );
    }

    public function testConfirmedSimilarStoreNameIsCreatedWithoutRepeatingSimilaritySearch(): void
    {
        $this->assertConfirmedNameIsSaved('create');
    }

    public function testConfirmedSimilarStoreRenameIsSavedWithoutRepeatingSimilaritySearch(): void
    {
        $this->assertConfirmedNameIsSaved('rename');
    }

    private function assertConfirmedNameIsSaved(string $operation): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $user = new User(123456);
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
        $name = 'Apteka Galla';
        $storeId = Store::create($family->getId(), StoreName::fromString('Old name'), $user->getId())->getId();
        $savedStore = Store::create($family->getId(), StoreName::fromString($name), $user->getId());
        $commandBus = $this->createMock(MessageBusDispatcherInterface::class);
        $commandBus->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::callback(static fn(object $query): bool => $query instanceof FindStoreNameConflictQuery
                && $query->familyId === $family->getId()
                && $query->requestedByUserId === $user->getId()
                && $query->name === $name
                && ($operation === 'rename'
                    ? (string) $query->excludeStoreId === (string) $storeId
                    : $query->excludeStoreId === null)))
            ->willReturn(null);
        $commandClass = $operation === 'rename' ? RenameStoreCommand::class : CreateStoreCommand::class;
        $commandBus->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::callback(static fn(object $command): bool => $command instanceof $commandClass
                && $command->name === $name))
            ->willReturn($savedStore);
        $utils = new CatalogFlowUtils(
            $this->createMock(TelegramApiClientInterface::class),
            $this->createMock(UserInteractionStateRepositoryInterface::class),
            $commandBus,
            $this->createMock(TranslatorInterface::class),
        );
        $handler = new StoreNameInputHandler(
            $utils,
            new MapExceptionToTranslatableMessage([]),
            'catalog:list:store',
        );
        $data = ['type' => 'store', 'operation' => $operation, 'value' => $name];
        if ($operation === 'rename') {
            $data['id'] = (string) $storeId;
        }
        $renderedStoreId = null;

        $handler->process(
            $context,
            $data,
            $name,
            static function (): void {},
            static function (TelegramFamilyMemberContext $context, Uuid $id) use (&$renderedStoreId): void {
                $renderedStoreId = $id;
            },
            true,
        );

        self::assertSame($savedStore->getId()->toUuid(), $renderedStoreId);
    }
}
