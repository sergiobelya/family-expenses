<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportTelegramState;
use App\Presentation\Telegram\Flow\ExpenseReports\RedisExpenseReportTelegramStateRepository;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;

final class RedisExpenseReportTelegramStateRepositoryTest extends TestCase
{
    public function testStoresOnlyTelegramRoutingAndDeliveryState(): void
    {
        $cache = new ArrayAdapter();
        $state = $this->state();
        $repository = new RedisExpenseReportTelegramStateRepository($cache);
        $repository->save($state);

        $item = $cache->getItem('telegram.expense-report.' . $state->userId . '.' . $state->reportId);
        self::assertTrue($item->isHit());
        self::assertSame([
            'report_id',
            'family_id',
            'user_id',
            'telegram_user_id',
            'chat_id',
            'language',
            'family_name',
            'progress_message_id',
            'revision',
        ], array_keys(json_decode((string) $item->get(), true, 512, JSON_THROW_ON_ERROR)));
    }

    public function testRestoresTelegramPointerAndProgressMessage(): void
    {
        $state = $this->state();
        $cache = new ArrayAdapter();
        $repository = new RedisExpenseReportTelegramStateRepository($cache);
        $repository->save($state);

        $restored = $repository->find(
            (string) $state->reportId,
            (string) $state->userId,
        );

        self::assertNotNull($restored);
        self::assertEquals($state, $restored);
    }

    private function state(): ExpenseReportTelegramState
    {
        return new ExpenseReportTelegramState(
            ExpenseReportId::fromString(Uuid::v7()->toRfc4122()),
            FamilyId::fromString(Uuid::v7()->toRfc4122()),
            UserId::fromString(Uuid::v7()->toRfc4122()),
            123456,
            123456,
            'en',
            'Family',
            654321,
            3,
        );
    }
}
