<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Flow\Expense\ExpenseCardRenderer;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftCallbackData;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftScreen;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftSession;
use App\Presentation\Telegram\Flow\Expense\ExpenseDraftStep;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseCardRendererTest extends TestCase
{
    public function testFormatDateUsesTheRequestedLocale(): void
    {
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $renderer = new ExpenseCardRenderer($telegram, $translator, new MoneyAmountFormatter());
        $date = new DateTimeImmutable('2026-10-25', new DateTimeZone('UTC'));

        $ukrainian = $renderer->formatDate($date, 'UTC', 'uk');
        $polish = $renderer->formatDate($date, 'UTC', 'pl');

        self::assertStringContainsString('жовт', mb_strtolower($ukrainian));
        self::assertStringContainsString('paź', mb_strtolower($polish));
    }

    public function testRejectedEditSendsNewCardAndClosesThePreviousOne(): void
    {
        $editCalls = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(2))
            ->method('editMessageText')
            ->willReturnCallback(static function (
                int|string $chatId,
                int $messageId,
                string $text,
                ?array $replyMarkup
            ) use (&$editCalls): array {
                $editCalls[] = [$chatId, $messageId, $text, $replyMarkup];

                return count($editCalls) === 1
                    ? ['ok' => false, 'description' => 'Message to edit not found']
                    : ['ok' => true, 'result' => ['message_id' => $messageId]];
            });
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->with(111, 'updated card', null)
            ->willReturn(['result' => ['message_id' => 42]]);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $key): string => $key);
        $renderer = new ExpenseCardRenderer($telegram, $translator, new MoneyAmountFormatter());

        self::assertSame(42, $renderer->render(111, 41, 'updated card', []));
        self::assertSame([
            [111, 41, 'updated card', ['inline_keyboard' => []]],
            [111, 41, 'expense.add.card.moved', ['inline_keyboard' => []]],
        ], $editCalls);
    }

    public function testReviewRenderStoresReplacementCardMessageId(): void
    {
        $editCalls = 0;
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::exactly(2))
            ->method('editMessageText')
            ->willReturnCallback(static function () use (&$editCalls): array {
                $editCalls++;

                return $editCalls === 1
                    ? ['ok' => false, 'description' => 'Message to edit not found']
                    : ['ok' => true, 'result' => ['message_id' => 41]];
            });
        $telegram->expects(self::once())
            ->method('sendMessage')
            ->willReturn(['result' => ['message_id' => 42]]);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $key): string => $key);
        $formatter = new MoneyAmountFormatter();
        $callbackData = new ExpenseDraftCallbackData();
        $screen = new ExpenseDraftScreen(
            new ExpenseCardRenderer($telegram, $translator, $formatter),
            $callbackData,
            $telegram,
            $translator,
            $this->createMock(MessageBusDispatcherInterface::class),
            $formatter,
        );
        $user = User::create(123456, 'en');
        $family = Family::create(
            'Test family',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('PLN'),
            CurrencyCode::fromString('PLN'),
        );
        $context = new TelegramFamilyMemberContext(new TelegramUserContext($user, 'en', 123456, 111), $family);
        $session = ExpenseDraftSession::createNew($context, ExpenseDraftStep::REVIEW);
        $session->interaction->setCardMessage(41);

        $screen->renderReviewSummary($context, $session, 41);

        self::assertSame(42, $session->interaction->cardMessageId);
    }
}
