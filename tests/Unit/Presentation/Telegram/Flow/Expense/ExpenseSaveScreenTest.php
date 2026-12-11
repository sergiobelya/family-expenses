<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Currency\Domain\ValueObject\ExchangeRateValue;
use App\Expense\Application\Draft\ExpenseConversionDraft;
use App\Expense\Application\Draft\ExpenseConversionLookupStatus;
use App\Expense\Application\ExpenseConversionSnapshot;
use App\Expense\Domain\ValueObject\ExpenseConversionRateType;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftSession;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Presentation\Telegram\Flow\Expense\ExpenseSaveScreen;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[CoversClass(ExpenseSaveScreen::class)]
final class ExpenseSaveScreenTest extends TestCase
{
    public function testSuccessCardShowsManualConversionFromTheSavedSnapshot(): void
    {
        $context = $this->context();
        $session = ExpenseDraftSession::createNew(
            $context,
            ExpenseDraftStep::REVIEW,
            new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC')),
        );
        $session->draft->setAmount('100.00', 'PLN');
        $session->draft->setPurchaseDate(new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC')));
        $date = $session->draft->purchaseDate;
        self::assertNotNull($date);
        $snapshot = ExpenseConversionSnapshot::manual(
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
            ExchangeRateValue::fromString('0.25'),
            $date,
        );
        $session->draft->setConversionDraft(new ExpenseConversionDraft(
            $snapshot->sourceCurrency,
            $snapshot->targetCurrency,
            $date,
            'nbp',
            $session->draft->revision,
            ExpenseConversionLookupStatus::AVAILABLE,
            manualSnapshot: $snapshot,
            selectedRateType: ExpenseConversionRateType::MANUAL,
        ));
        $session->draft->setStatus(\App\Expense\Application\Draft\ExpenseDraftStatus::SAVED);
        $session->interaction->setCardMessage(55);

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $renderedText = '';
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->with(
                111,
                55,
                self::callback(static function (string $text) use (&$renderedText): bool {
                    $renderedText = $text;
                    return true;
                }),
                self::anything(),
                self::anything(),
                false,
            )
            ->willReturn(55);

        $screen = $this->screen($telegram);
        self::assertSame(55, $screen->renderSuccess($context, $session));
        self::assertStringContainsString('expense.add.success.conversion_manual', $renderedText);
        self::assertStringContainsString('25.00', $renderedText);
    }

    public function testSuccessCardDoesNotShowConversionWhenCurrencyDiffersOnlyByCase(): void
    {
        $context = $this->context();
        $session = ExpenseDraftSession::createNew(
            $context,
            ExpenseDraftStep::REVIEW,
            new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC')),
        );
        $session->draft->setAmount('100.00', 'usd');
        $session->draft->setPurchaseDate(new DateTimeImmutable('2026-01-15', new DateTimeZone('UTC')));
        $session->draft->setStatus(\App\Expense\Application\Draft\ExpenseDraftStatus::SAVED);
        $session->interaction->setCardMessage(55);

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $renderedText = '';
        $telegram->expects(self::once())
            ->method('editMessageOrReplace')
            ->with(
                111,
                55,
                self::callback(static function (string $text) use (&$renderedText): bool {
                    $renderedText = $text;
                    return true;
                }),
                self::anything(),
                self::anything(),
                false,
            )
            ->willReturn(55);

        $screen = $this->screen($telegram);
        $screen->renderSuccess($context, $session);

        self::assertStringNotContainsString('expense.add.success.conversion_none', $renderedText);
    }

    private function screen(TelegramApiClientInterface $telegram): ExpenseSaveScreen
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static function (string $key, array $parameters = []): string {
            return $key . ' ' . implode(' ', array_map('strval', $parameters));
        });
        $formatter = new MoneyAmountFormatter();
        $messageBusDispatcher = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBusDispatcher->method('dispatchQuery')->willReturn([]);
        $draftScreen = new ExpenseDraftScreen(
            new ExpenseCardRenderer($telegram, $translator, $formatter),
            new ExpenseDraftCallbackData(),
            $telegram,
            $translator,
            $messageBusDispatcher,
            $formatter,
        );

        return new ExpenseSaveScreen(
            $draftScreen,
            new ExpenseDraftCallbackData(),
            new ExpenseCardRenderer($telegram, $translator, $formatter),
            $formatter,
            $telegram,
            $translator,
        );
    }

    private function context(): TelegramFamilyMemberContext
    {
        $user = User::create(123456, 'en');
        $family = Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('USD'),
        );

        return new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
    }
}
