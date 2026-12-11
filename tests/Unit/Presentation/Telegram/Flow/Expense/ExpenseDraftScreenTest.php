<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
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
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseDraftScreenTest extends TestCase
{
    public function testDatePickerUsesAbbreviatedMonthNamesInHeaderRow(): void
    {
        $context = $this->createContext();
        $session = ExpenseDraftSession::createNew(
            $context,
            now: new DateTimeImmutable('2025-10-15', new DateTimeZone('UTC')),
        );
        $session->draft->setPurchaseDate(new DateTimeImmutable('2025-10-15', new DateTimeZone('UTC')));

        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(
                $context->chatId,
                self::anything(),
                self::callback(static function (?array $replyMarkup): bool {
                    if ($replyMarkup === null) {
                        return false;
                    }

                    $headerButtons = $replyMarkup['inline_keyboard'][0] ?? [];
                    self::assertSame(
                        ['‹ Sep 2025', 'Oct 2025', 'Nov 2025 ›'],
                        array_column($headerButtons, 'text'),
                    );

                    return true;
                }),
            )
            ->willReturn(['result' => ['message_id' => 42]]);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $key);
        $formatter = new MoneyAmountFormatter();
        $screen = new ExpenseDraftScreen(
            new ExpenseCardRenderer($telegram, $translator, $formatter),
            new ExpenseDraftCallbackData(),
            $telegram,
            $translator,
            $this->createMock(MessageBusDispatcherInterface::class),
            $formatter,
        );

        self::assertSame(42, $screen->renderDatePrompt($context, $session, null));
    }

    private function createContext(): TelegramFamilyMemberContext
    {
        $user = User::create(123456, 'en');
        $family = Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );

        return new TelegramFamilyMemberContext(
            new TelegramUserContext($user, 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
    }
}
