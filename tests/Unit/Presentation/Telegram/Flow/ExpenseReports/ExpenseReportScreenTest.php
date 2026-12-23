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
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportCallbackData;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportRateChoiceScreen;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportScreen;
use App\Reporting\Application\Projection\ExpenseReportRateRequirement;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
use App\Presentation\Telegram\Flow\ExpenseReports\ExpenseReportSession;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseReportScreenTest extends TestCase
{
    public function testSettingsOffersReviewButDoesNotGenerateWhenRateChoicesAreNeeded(): void
    {
        $keyboard = null;
        $client = $this->createMock(TelegramApiClientInterface::class);
        $client->expects(self::once())
            ->method('sendMessage')
            ->willReturnCallback(static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$keyboard): array {
                $keyboard = $replyMarkup;

                return ['result' => ['message_id' => 501]];
            });
        $screen = $this->screen($client);

        $messageId = $screen->showSettings(
            $this->context(),
            $this->session(),
            new ExpenseReportRateRequirements(2, [
                new ExpenseReportRateRequirement(CurrencyCode::fromString('EUR'), 2),
            ]),
            null,
        );

        self::assertSame(501, $messageId);
        $actions = $this->actions($keyboard);
        self::assertContains('r', $actions);
        self::assertNotContains('x', $actions);
    }

    public function testSettingsOffersGenerateDirectlyWhenNoRateChoicesAreNeeded(): void
    {
        $keyboard = null;
        $client = $this->createMock(TelegramApiClientInterface::class);
        $client->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$keyboard): array {
                $keyboard = $replyMarkup;

                return ['result' => ['message_id' => 502]];
            },
        );

        $this->screen($client)->showSettings(
            $this->context(),
            $this->session(),
            new ExpenseReportRateRequirements(3, []),
            null,
        );

        $actions = $this->actions($keyboard);
        self::assertContains('x', $actions);
        self::assertNotContains('r', $actions);
    }

    public function testSettingsMarksCurrentMonthAsSelected(): void
    {
        $keyboard = null;
        $client = $this->createMock(TelegramApiClientInterface::class);
        $client->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $text, ?array $replyMarkup) use (&$keyboard): array {
                $keyboard = $replyMarkup;

                return ['result' => ['message_id' => 503]];
            },
        );

        $this->screen($client)->showSettings(
            $this->context(),
            $this->session(),
            new ExpenseReportRateRequirements(1, []),
            null,
            currentMonthSelected: true,
        );

        self::assertSame('expense.report.this_month_selected', $this->textForAction($keyboard, 't'));
    }

    public function testRateChoiceScreenIncludesPairSpecificActionsAndFinalGenerateAction(): void
    {
        $keyboard = null;
        $client = $this->createMock(TelegramApiClientInterface::class);
        $client->expects(self::once())
            ->method('editMessageOrReplace')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $text,
                array $replyMarkup,
            ) use (&$keyboard): int {
                $keyboard = $replyMarkup;

                return $messageId;
            });

        $this->rateChoiceScreen($client)->showRateChoices(
            $this->context(),
            $this->session(),
            new ExpenseReportRateRequirements(1, [
                new ExpenseReportRateRequirement(CurrencyCode::fromString('EUR'), 1),
            ]),
            501,
        );

        $actions = $this->actions($keyboard);
        self::assertSame(['a', 'm', 'aa', 'x', 'b'], $actions);
    }

    public function testMonthPickerProvidesMonthSelectionAndYearNavigation(): void
    {
        $keyboard = null;
        $client = $this->createMock(TelegramApiClientInterface::class);
        $client->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $text, array $replyMarkup) use (&$keyboard): int {
                $keyboard = $replyMarkup;

                return $messageId;
            },
        );

        $this->screen($client)->showMonthPicker(
            $this->context(),
            $this->session(),
            2026,
            'month_picker',
            null,
            501,
        );

        $actions = $this->actions($keyboard);
        self::assertCount(12, array_filter($actions, static fn(string $action): bool => $action === 'p'));
        self::assertCount(2, array_filter($actions, static fn(string $action): bool => $action === 'y'));
    }

    /** @param array<string, mixed>|null $keyboard
     *  @return list<string>
     */
    private function actions(?array $keyboard): array
    {
        self::assertIsArray($keyboard);
        self::assertIsArray($keyboard['inline_keyboard'] ?? null);
        $actions = [];
        foreach ($keyboard['inline_keyboard'] as $row) {
            self::assertIsArray($row);
            foreach ($row as $button) {
                self::assertIsArray($button);
                $callback = $this->callbackData()->parse($button['callback_data'] ?? null);
                if ($callback !== null) {
                    $actions[] = $callback->action;
                }
            }
        }

        return $actions;
    }

    /** @param array<string, mixed>|null $keyboard */
    private function textForAction(?array $keyboard, string $action): ?string
    {
        self::assertIsArray($keyboard);
        self::assertIsArray($keyboard['inline_keyboard'] ?? null);
        foreach ($keyboard['inline_keyboard'] as $row) {
            self::assertIsArray($row);
            foreach ($row as $button) {
                self::assertIsArray($button);
                if ($this->callbackData()->parse($button['callback_data'] ?? null)?->action === $action) {
                    return is_string($button['text'] ?? null) ? $button['text'] : null;
                }
            }
        }

        return null;
    }

    private function screen(TelegramApiClientInterface $client): ExpenseReportScreen
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);

        return new ExpenseReportScreen($client, $translator, $this->callbackData());
    }

    private function rateChoiceScreen(TelegramApiClientInterface $client): ExpenseReportRateChoiceScreen
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);

        return new ExpenseReportRateChoiceScreen($client, $translator, $this->callbackData());
    }

    private function callbackData(): ExpenseReportCallbackData
    {
        return new ExpenseReportCallbackData();
    }

    private function context(): TelegramFamilyMemberContext
    {
        $family = Family::create(
            'Family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );

        return new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 123456),
            FamilySettingsView::fromFamily($family),
        );
    }

    private function session(): ExpenseReportSession
    {
        return new ExpenseReportSession(
            Uuid::v7()->toRfc4122(),
            FamilyId::fromString(Uuid::v7()->toRfc4122()),
            UserId::fromString(Uuid::v7()->toRfc4122()),
            123456,
            CurrencyCode::fromString('PLN'),
            new DateTimeImmutable('2026-03-01', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-03-31', new DateTimeZone('UTC')),
            ReportTimeGrouping::DAY,
            false,
            false,
            0,
            [],
            null,
            false,
            'Family',
            'en',
            null,
            null,
            [],
        );
    }
}
