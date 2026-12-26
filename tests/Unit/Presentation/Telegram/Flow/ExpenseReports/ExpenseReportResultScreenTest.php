<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\UserId;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallback;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultPaginator;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportResultTextBuilder;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportGenerationStage;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
use App\Reporting\Application\Projection\ExpenseReportRateRequirement;
use App\Reporting\Application\Result\ExpenseReportRow;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSession;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Uid\Uuid;

final class ExpenseReportResultScreenTest extends TestCase
{
    public function testCsvExportProgressAndFailureOfferStatusAndRetryActions(): void
    {
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::generate(),
            UserId::generate(),
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T00:00:00+00:00'),
            ReportTimeGrouping::DAY,
            false,
            false,
            3,
            [],
            null,
            false,
            'Family',
            language: 'en',
            generationStage: null,
            progressMessageId: null,
            unavailableCurrencies: [],
        );
        $keyboards = [];
        $texts = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(8))
            ->method('sendMessage')
            ->willReturnCallback(static function (
                int|string $chatId,
                string $text,
                ?array $replyMarkup,
            ) use (&$keyboards, &$texts): array {
                $keyboards[] = $replyMarkup;
                $texts[] = $text;

                return ['ok' => true, 'result' => ['message_id' => 801]];
            });
        $translator = $this->translator();
        $screen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );

        $screen->showExportProgress($session, 2, ExpenseReportExportFormat::CSV, null);
        $screen->showExportFailure($session, 2, ExpenseReportExportFormat::CSV, null);
        $screen->showExportFailure($session, 2, ExpenseReportExportFormat::CSV, null, false);
        $screen->showExportProgress($session, 2, ExpenseReportExportFormat::XLSX, null);
        $screen->showExportFailure($session, 2, ExpenseReportExportFormat::XLSX, null);
        $screen->showExportFailure($session, 2, ExpenseReportExportFormat::XLSX, null, false);
        $screen->showExportFailure($session, 2, ExpenseReportExportFormat::CSV, null, true, true);
        $screen->showExportFailure($session, 2, ExpenseReportExportFormat::XLSX, null, true, true);

        self::assertSame(['st', 'rr'], $this->actions($keyboards[0]));
        self::assertSame(['cr', 'rr'], $this->actions($keyboards[1]));
        self::assertSame(['rr'], $this->actions($keyboards[2]));
        self::assertSame(['st', 'rr'], $this->actions($keyboards[3]));
        self::assertSame(['cr', 'rr'], $this->actions($keyboards[4]));
        self::assertSame(['rr'], $this->actions($keyboards[5]));
        self::assertSame(['cr', 'rr'], $this->actions($keyboards[6]));
        self::assertSame(['cr', 'rr'], $this->actions($keyboards[7]));
        self::assertSame([
            'expense.report.export_preparing',
            'expense.report.export_failed',
            'expense.report.export_stale',
            'expense.report.export_xlsx_preparing',
            'expense.report.export_xlsx_failed',
            'expense.report.export_stale',
            'expense.report.export_delivery_failed',
            'expense.report.export_xlsx_delivery_failed',
        ], $texts);
    }

    public function testIncompleteReportShowsEscapedRowsRepeatedHeadingsAndReportActions(): void
    {
        $aggregate = new ExpenseReportAggregate(
            '2026-03-01',
            '2026-03-31',
            CurrencyCode::fromString('PLN'),
            ReportTimeGrouping::DAY,
            true,
            false,
            MoneyAmount::fromDecimal('25.00', CurrencyCode::fromString('PLN')),
            2,
            1,
            [new ExpenseReportRow(
                '2026-03-01',
                '2026-03-01',
                null,
                '<Corner shop>',
                null,
                null,
                MoneyAmount::fromDecimal('25.00', CurrencyCode::fromString('PLN')),
                1,
            )],
            [new ExpenseReportRateDetail(
                CurrencyCode::fromString('EUR'),
                CurrencyCode::fromString('PLN'),
                '4.2000',
                new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
                'ECB',
                'ECB',
                false,
                ReportRateBasis::AUTOMATIC_HISTORICAL,
                'automatic',
            )],
        );
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::generate(),
            UserId::generate(),
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T00:00:00+00:00'),
            ReportTimeGrouping::DAY,
            true,
            false,
            3,
            [],
            $aggregate,
            false,
            familyName: '<Family>',
            language: 'en',
            generationStage: null,
            progressMessageId: null,
            unavailableCurrencies: [],
        );
        $sentText = null;
        $keyboard = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->willReturnCallback(static function (
                int|string $chatId,
                string $text,
                ?array $replyMarkup,
            ) use (&$sentText, &$keyboard): array {
                $sentText = $text;
                $keyboard = $replyMarkup;

                return ['ok' => true, 'result' => ['message_id' => 501]];
            });
        $screen = new ExpenseReportResultScreen(
            $telegram,
            $this->translator(),
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($this->translator()),
        );

        self::assertSame(501, $screen->showReport($session, $aggregate, 0, null));
        self::assertIsString($sentText);
        self::assertStringContainsString('&lt;Family&gt;', $sentText);
        self::assertStringContainsString('Converted subtotal: 25 PLN', $sentText);
        self::assertStringContainsString('1 expense(s) could not be converted', $sentText);
        self::assertStringContainsString('Period · Store · Amount · Unconverted', $sentText);
        self::assertStringContainsString('&lt;Corner shop&gt;', $sentText);
        self::assertSame(['rd', 'ex', 'cs', 'nr'], $this->actions($keyboard));
    }

    public function testProgressCardUsesGeneratingCopyAfterRateResolution(): void
    {
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::generate(),
            UserId::generate(),
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T00:00:00+00:00'),
            ReportTimeGrouping::ENTIRE_PERIOD,
            false,
            false,
            0,
            [],
            null,
            false,
            'Family',
            'en',
            generationStage: ExpenseReportGenerationStage::GENERATING,
            progressMessageId: null,
            unavailableCurrencies: [],
        );
        $text = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $message, ?array $replyMarkup) use (&$text): array {
                $text = $message;

                return ['ok' => true, 'result' => ['message_id' => 602]];
            },
        );
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $screen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );

        self::assertSame(602, $screen->showProgress($session, null));
        self::assertSame('expense.report.generating_report', $text);
    }

    public function testPaginationKeepsPageCallbacksAndRateDetailsReturnPage(): void
    {
        $currency = CurrencyCode::fromString('PLN');
        $aggregate = new ExpenseReportAggregate(
            '2026-03-01',
            '2026-03-31',
            $currency,
            ReportTimeGrouping::DAY,
            true,
            false,
            MoneyAmount::fromDecimal('30', $currency),
            3,
            0,
            [
                new ExpenseReportRow('2026-03-01', '2026-03-01', null, str_repeat('A', 1600), null, null, MoneyAmount::fromDecimal('10', $currency), 1),
                new ExpenseReportRow('2026-03-02', '2026-03-02', null, str_repeat('B', 1600), null, null, MoneyAmount::fromDecimal('10', $currency), 1),
                new ExpenseReportRow('2026-03-03', '2026-03-03', null, str_repeat('C', 1600), null, null, MoneyAmount::fromDecimal('10', $currency), 1),
            ],
            [],
        );
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::generate(),
            UserId::generate(),
            123456,
            $currency,
            new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T00:00:00+00:00'),
            ReportTimeGrouping::DAY,
            true,
            false,
            2,
            [],
            $aggregate,
            false,
            'Family',
            language: 'en',
            generationStage: null,
            progressMessageId: null,
            unavailableCurrencies: [],
        );
        $cards = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(2))
            ->method('sendMessage')
            ->willReturnCallback(static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$cards): array {
                $cards[] = [$text, $replyMarkup];

                return ['ok' => true, 'result' => ['message_id' => 700 + count($cards)]];
            });
        $translator = $this->translator();
        $screen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );

        $screen->showReport($session, $aggregate, 0, null);
        $screen->showReport($session, $aggregate, 1, null);

        self::assertStringContainsString('Page 1 of 3', $cards[0][0]);
        self::assertStringContainsString(str_repeat('A', 100), $cards[0][0]);
        self::assertStringNotContainsString(str_repeat('B', 100), $cards[0][0]);
        self::assertStringContainsString('Page 2 of 3', $cards[1][0]);
        self::assertStringContainsString(str_repeat('B', 100), $cards[1][0]);
        self::assertStringContainsString('Period · Store · Amount', $cards[1][0]);
        self::assertSame('1', $this->callbackForAction($cards[0][1], 'pg')?->value);
        $rateDetails = $this->callbackForAction($cards[1][1], 'rd');
        self::assertInstanceOf(ExpenseReportCallback::class, $rateDetails);
        self::assertSame('rd', $rateDetails->action);
        self::assertSame('0-1', $rateDetails->value);
    }

    public function testConfirmedUnavailableRateOffersManualAndUnconvertedChoices(): void
    {
        $session = new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::generate(),
            UserId::generate(),
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-03-31T00:00:00+00:00'),
            ReportTimeGrouping::DAY,
            false,
            false,
            1,
            [],
            null,
            false,
            'Family',
            language: 'en',
            generationStage: null,
            progressMessageId: null,
            unavailableCurrencies: ['EUR'],
        );
        $keyboard = null;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->willReturnCallback(static function (
                int|string $chatId,
                string $text,
                ?array $replyMarkup,
            ) use (&$keyboard): array {
                $keyboard = $replyMarkup;

                return ['ok' => true, 'result' => ['message_id' => 801]];
            });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);
        $screen = new ExpenseReportResultScreen(
            $telegram,
            $translator,
            new ExpenseReportCallbackData(),
            new ExpenseReportResultPaginator(),
            new ExpenseReportResultTextBuilder($translator),
        );
        $requirements = new ExpenseReportRateRequirements(2, [
            new ExpenseReportRateRequirement(CurrencyCode::fromString('EUR'), 2),
        ]);

        $screen->showUnavailableChoices($session, $requirements, ['EUR'], null);

        self::assertSame(['a', 'm', 'u', 'aa', 'x', 'b'], $this->actions($keyboard));
    }

    private function translator(): TranslatorInterface
    {
        $messages = [
            'expense.report.result_title' => 'Report · %{family_name}',
            'expense.report.summary' => 'Period: %{period_start} – %{period_end}\nGrouping: %{grouping}\nCurrency: %{currency}',
            'expense.report.group_day' => 'By day',
            'expense.report.converted_subtotal' => 'Converted subtotal: %{amount} %{currency}',
            'expense.report.incomplete_total' => '%{count} expense(s) could not be converted',
            'expense.report.page' => 'Page %{current} of %{total}',
            'expense.report.table_heading' => 'Report details',
            'expense.report.column_period' => 'Period',
            'expense.report.column_store' => 'Store',
            'expense.report.column_category' => 'Category',
            'expense.report.column_amount' => 'Amount',
            'expense.report.column_unconverted' => 'Unconverted',
            'expense.report.store_value' => '%{name}',
        ];
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static function (string $id, array $parameters = []) use ($messages): string {
            return strtr($messages[$id] ?? $id, $parameters);
        });

        return $translator;
    }

    /** @param array<string, mixed>|null $keyboard
     *  @return list<string>
     */
    private function actions(?array $keyboard): array
    {
        self::assertIsArray($keyboard);
        $actions = [];
        foreach ($keyboard['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                $callbackData = $button['callback_data'] ?? null;
                if (!is_string($callbackData)) {
                    continue;
                }
                $callback = (new ExpenseReportCallbackData())->parse($callbackData);
                if ($callback !== null) {
                    $actions[] = $callback->action;
                }
            }
        }

        return $actions;
    }

    /** @param array<string, mixed>|null $keyboard */
    private function callbackForAction(?array $keyboard, string $action): ?ExpenseReportCallback
    {
        self::assertIsArray($keyboard);
        foreach ($keyboard['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                $callbackData = $button['callback_data'] ?? null;
                if (!is_string($callbackData)) {
                    continue;
                }
                $callback = (new ExpenseReportCallbackData())->parse($callbackData);
                if ($callback?->action === $action) {
                    return $callback;
                }
            }
        }

        return null;
    }
}
