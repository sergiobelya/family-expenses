<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Catalog;

use App\Catalog\Application\Command\DeleteStoreCommand;
use App\Catalog\Application\Query\ListStoresQuery;
use App\Catalog\Domain\Exception\CatalogEntryNotFoundException;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Catalog\CatalogFlowUtils;
use App\Presentation\Telegram\Flow\Catalog\StoreEntryScreen;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class StoreEntryScreenTest extends TestCase
{
    public function testDeletingStoreAlreadyRemovedFromFamilyReturnsToList(): void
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
        $storeId = StoreId::generate();
        $command = new DeleteStoreCommand($family->getId(), $storeId, $user->getId());
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatchCommand')
            ->with(self::isInstanceOf(DeleteStoreCommand::class))
            ->willThrowException(new HandlerFailedException(
                new Envelope($command),
                [CatalogEntryNotFoundException::forEntry('store', (string) $storeId)],
            ));
        $messageBus->expects(self::once())
            ->method('dispatchQuery')
            ->with(self::isInstanceOf(ListStoresQuery::class))
            ->willReturn([]);

        $state = new UserInteractionState(123456, CatalogFlowUtils::FLOW_NAME, 'delete_confirmation', [
            'message_id' => 55,
            'type' => 'store',
            'id' => (string) $storeId,
        ]);
        $stateRepository = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $stateRepository->method('get')->willReturn($state);
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->with(
                111,
                55,
                self::callback(static fn(string $text): bool => str_contains($text, 'catalog.unavailable')),
                self::isType('array'),
                self::anything(),
                true,
            )
            ->willReturn(55);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $utils = new CatalogFlowUtils($telegram, $stateRepository, $messageBus, $translator);
        $screen = new StoreEntryScreen($utils, new MapExceptionToTranslatableMessage([]));

        $screen->deleteEntry($context, $storeId->toUuid());
    }
}
