<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportFlowHandler;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportOutcomeDeliveryInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateChoiceFlowInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultFlowInterface;
use App\Reporting\Application\Api\ExpenseReportServiceInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSession;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSessionPresenterInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSettingsFlowInterface;
use App\Reporting\Application\Result\ExpenseReportView;
use App\Reporting\Domain\ValueObject\ExpenseReportId;
use App\Reporting\Domain\ValueObject\ExpenseReportStatus;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseReportFlowHandlerTest extends TestCase
{
    public function testReportsCommandUsesCurrentContextToRecoverPendingOutcome(): void
    {
        $family = Family::create(
            'Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );
        $user = new User(123456);
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 123456),
            FamilySettingsView::fromFamily($family),
        );
        $outcomeDelivery = $this->createMock(ExpenseReportOutcomeDeliveryInterface::class);
        $outcomeDelivery->expects(self::once())
            ->method('deliverPendingForUser')
            ->with($context)
            ->willReturn(true);
        $settingsFlow = $this->createMock(ExpenseReportSettingsFlowInterface::class);
        $settingsFlow->expects(self::never())->method('start');
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $handler = new ExpenseReportFlowHandler(
            $this->createMock(TelegramApiClientInterface::class),
            $this->createMock(ExpenseReportServiceInterface::class),
            $this->createMock(ExpenseReportSessionPresenterInterface::class),
            new ExpenseReportCallbackData(),
            $settingsFlow,
            $this->createMock(ExpenseReportRateChoiceFlowInterface::class),
            $this->createMock(ExpenseReportResultFlowInterface::class),
            $outcomeDelivery,
            $translator,
        );
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => [
                'message_id' => 1,
                'from' => ['id' => 123456],
                'chat' => ['id' => 123456],
                'text' => '/reports',
            ],
        ]);

        $handler->handle($update, $context);
    }

    public function testCallbackIsAcknowledgedBeforeSettingsFlowCanFail(): void
    {
        $family = Family::create(
            'Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );
        $user = new User(123456);
        $familyId = $family->getId();
        $userId = $user->getId();
        $reportId = ExpenseReportId::fromString(Uuid::v7()->toRfc4122());
        $report = new ExpenseReportView(
            $reportId,
            $familyId,
            $userId,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::DAY,
            false,
            false,
            4,
            [],
            ExpenseReportStatus::DRAFT,
            null,
            null,
        );
        $session = new ExpenseReportSession(
            (string) $reportId,
            $familyId,
            $userId,
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::DAY,
            false,
            false,
            4,
            [],
            null,
            false,
            'Family',
            'en',
            null,
            501,
            [],
            ExpenseReportStatus::DRAFT,
        );
        $events = [];

        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::once())
            ->method('answerCallbackQuery')
            ->with('callback-id')
            ->willReturnCallback(static function () use (&$events): bool {
                $events[] = 'callback_acknowledged';

                return true;
            });
        $reports = $this->createMock(ExpenseReportServiceInterface::class);
        $reports->expects(self::once())
            ->method('find')
            ->with((string) $reportId, $familyId, $userId)
            ->willReturn($report);
        $presenter = $this->createMock(ExpenseReportSessionPresenterInterface::class);
        $presenter->expects(self::once())->method('present')->willReturn($session);
        $settingsFlow = $this->createMock(ExpenseReportSettingsFlowInterface::class);
        $settingsFlow->expects(self::once())
            ->method('handleCallback')
            ->willReturnCallback(static function () use (&$events): never {
                $events[] = 'report_query_started';
                throw new \RuntimeException('Report read failed.');
            });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $callbackData = new ExpenseReportCallbackData();
        $handler = new ExpenseReportFlowHandler(
            $telegramClient,
            $reports,
            $presenter,
            $callbackData,
            $settingsFlow,
            $this->createMock(ExpenseReportRateChoiceFlowInterface::class),
            $this->createMock(ExpenseReportResultFlowInterface::class),
            $this->createMock(ExpenseReportOutcomeDeliveryInterface::class),
            $translator,
        );
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 123456),
            FamilySettingsView::fromFamily($family),
        );
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'callback-id',
                'from' => ['id' => 123456],
                'message' => ['message_id' => 501, 'chat' => ['id' => 123456]],
                'data' => $callbackData->build('t', (string) $reportId, 4),
            ],
        ]);

        try {
            $handler->handle($update, $context);
            self::fail('The settings read should fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Report read failed.', $exception->getMessage());
        }

        self::assertSame(['callback_acknowledged', 'report_query_started'], $events);
    }
}
