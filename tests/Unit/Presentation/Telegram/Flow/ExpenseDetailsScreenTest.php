<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\ExpenseId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Domain\ValueObject\UserId;
use App\Expense\Application\Query\ExpenseAllocationView;
use App\Expense\Application\Query\ExpenseDetails;
use App\Family\Domain\Entity\Family;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\Flow\Expense\MoneyAmountFormatter;
use App\Presentation\Telegram\Flow\ExpenseHistory\ExpenseDetailsScreen;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExpenseDetailsScreenTest extends TestCase
{
    public function testRendersEscapedDetailsAndAuthorActionsWithReportingCurrencyContext(): void
    {
        $context = $this->context('EUR');
        $details = $this->details(true, 'USD');
        $text = '';
        $keyboard = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('editMessageOrReplace')->willReturnCallback(
            static function (int|string $chatId, int $messageId, string $message, array $markup, string $replacedText) use (&$text, &$keyboard): int {
                self::assertSame(111, $chatId);
                self::assertSame(501, $messageId);
                $text = $message;
                $keyboard = $markup;

                return $messageId;
            },
        );

        $screen = new ExpenseDetailsScreen($telegram, $this->translator(), new MoneyAmountFormatter());
        $screen->render($context, $details, 501);

        self::assertStringContainsString('Smith &lt;Family&gt;', $text);
        self::assertStringContainsString('Market &lt;One&gt;', $text);
        self::assertStringContainsString('Food &amp; drinks', $text);
        self::assertStringContainsString('12.50 USD', $text);
        self::assertStringContainsString('Not converted (EUR)', $text);
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_EDIT_PREFIX . $details->expenseId->toRfc4122(),
            $keyboard['inline_keyboard'][0][0]['callback_data'],
        );
        self::assertSame(
            CallbackActions::EXPENSE_HISTORY_DELETE_PREFIX . $details->expenseId->toRfc4122(),
            $keyboard['inline_keyboard'][0][1]['callback_data'],
        );
        self::assertSame(CallbackActions::EXPENSE_HISTORY_BACK, $keyboard['inline_keyboard'][1][0]['callback_data']);
    }

    public function testNonAuthorSeesNoEditOrDeleteAndSameCurrencyUsesOriginalAmount(): void
    {
        $context = $this->context('USD');
        $details = $this->details(false, 'USD');
        $text = '';
        $keyboard = [];
        $telegram = $this->createMock(TelegramApiClientInterface::class);
        $telegram->expects(self::once())->method('sendMessage')->willReturnCallback(
            static function (int|string $chatId, string $message, ?array $markup) use (&$text, &$keyboard): array {
                self::assertSame(111, $chatId);
                $text = $message;
                $keyboard = $markup ?? [];

                return ['result' => ['message_id' => 502]];
            },
        );

        $screen = new ExpenseDetailsScreen($telegram, $this->translator(), new MoneyAmountFormatter());
        self::assertSame(502, $screen->render($context, $details, null));

        self::assertStringContainsString('Reporting amount: 12.50 USD', $text);
        self::assertCount(1, $keyboard['inline_keyboard']);
        self::assertSame(CallbackActions::EXPENSE_HISTORY_BACK, $keyboard['inline_keyboard'][0][0]['callback_data']);
    }

    private function details(bool $isAuthor, string $currency): ExpenseDetails
    {
        return new ExpenseDetails(
            ExpenseId::generate(),
            StoreId::generate(),
            'Market <One>',
            '12.50',
            $currency,
            new \DateTimeImmutable('2026-03-10T12:00:00+00:00'),
            UserId::generate(),
            $isAuthor,
            [new ExpenseAllocationView(CategoryId::generate(), 'Food & drinks', '12.50')],
        );
    }

    private function context(string $reportingCurrency): TelegramFamilyMemberContext
    {
        $family = Family::create(
            'Smith <Family>',
            Timezone::fromString('UTC'),
            CurrencyCode::fromString('USD'),
            CurrencyCode::fromString($reportingCurrency),
        );

        return new TelegramFamilyMemberContext(new TelegramUserContext(new User(123456), 'en', 123456, 111), $family);
    }

    private function translator(): TranslatorInterface
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn(string $id, array $parameters = []): string => strtr(match ($id) {
                'expense.history.details.header' => 'Details · %{family_name}',
                'expense.history.details.store' => 'Store: %{store_name}',
                'expense.history.details.date' => 'Date: %{date}',
                'expense.history.details.original_amount' => 'Original amount: %{amount}',
                'expense.history.details.categories' => 'Categories',
                'expense.history.details.allocation' => '• %{category_name} — %{amount}',
                'expense.history.details.reporting_amount' => 'Reporting amount: %{amount}',
                'expense.history.details.not_converted' => 'Not converted (%{currency})',
                'expense.history.details.edit' => 'Edit',
                'expense.history.details.delete' => 'Delete',
                'expense.history.details.back' => 'History',
                default => $id,
            }, $parameters),
        );

        return $translator;
    }
}
