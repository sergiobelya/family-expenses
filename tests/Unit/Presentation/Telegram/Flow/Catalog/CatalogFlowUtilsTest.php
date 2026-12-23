<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Catalog;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Interaction\UserInteractionStateRepositoryInterface;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Catalog\CatalogFlowUtils;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CatalogFlowUtilsTest extends TestCase
{
    public function testFailedCleanupDoesNotPreventReplacementCardStateFromBeingSaved(): void
    {
        $family = Family::create(
            'Smiths',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString('USD'),
        );
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
        $previousState = new UserInteractionState(123456, CatalogFlowUtils::FLOW_NAME, 'list', ['message_id' => 9]);

        $states = $this->createMock(UserInteractionStateRepositoryInterface::class);
        $states->expects(self::exactly(2))->method('get')->with(123456)->willReturn($previousState);
        $states->expects(self::once())->method('set')->with(self::callback(
            static fn(UserInteractionState $state): bool => $state->data['message_id'] === 10,
        ));

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->with(111, 9, 'Replacement card', ['inline_keyboard' => []], 'Replacement card', true)
            ->willReturn(10);

        $utils = new CatalogFlowUtils(
            $telegram,
            $states,
            $this->createMock(MessageBusDispatcherInterface::class),
            $this->createMock(TranslatorInterface::class),
        );

        $utils->render($context, 'Replacement card', ['inline_keyboard' => []], $previousState);
    }
}
