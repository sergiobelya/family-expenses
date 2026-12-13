<?php

namespace App\Tests\Unit\Currency\Infrastructure\Family;

use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Currency\Application\RateResolution\FamilyRateSettings;
use App\Currency\Infrastructure\Family\FamilyApplicationRateSettingsProvider;
use App\Family\Application\Api\FamilyRateSettingsView;
use App\Family\Application\Api\GetFamilyRateSettingsQuery;
use PHPUnit\Framework\TestCase;

final class FamilyApplicationRateSettingsProviderTest extends TestCase
{
    public function testMapsFamilyApplicationApiIntoCurrencyOwnedSettings(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(new GetFamilyRateSettingsQuery($familyId, $userId))
            ->willReturn(new FamilyRateSettingsView('USD', 'Europe/Warsaw', 'NBP'));

        $result = (new FamilyApplicationRateSettingsProvider($dispatcher))->findForUser($familyId, $userId);

        self::assertEquals(
            new FamilyRateSettings(
                CurrencyCode::fromString('USD'),
                Timezone::fromString('Europe/Warsaw'),
                'NBP',
            ),
            $result,
        );
    }

    public function testMissingFamilyRemainsUnavailable(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $dispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatchQuery')
            ->with(new GetFamilyRateSettingsQuery($familyId, $userId))
            ->willReturn(null);

        self::assertNull((new FamilyApplicationRateSettingsProvider($dispatcher))->findForUser($familyId, $userId));
    }
}
