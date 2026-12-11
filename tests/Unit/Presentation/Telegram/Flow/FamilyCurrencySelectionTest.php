<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow;

use App\Core\Application\Currency;
use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\Timezone;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Expense\Application\Query\GetExpenseCurrenciesByLastPurchaseQuery;
use App\Family\Application\Command\UpdateFamilySettingsCommand;
use App\Family\Domain\Entity\Family;
use App\Family\Application\Query\FamilySettingsView;
use App\Family\Application\Query\GetFamilySettingsQuery;
use App\Identity\Domain\Entity\User;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\FamilyCreation\FamilyCurrencyStep;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsCurrencyStep;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsCurrencyOptions;
use App\Presentation\Telegram\Flow\FamilySettings\FamilySettingsRenderer;
use App\Presentation\Telegram\Keyboard\FamilyCurrencySelectorKeyboard;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FamilyCurrencySelectionTest extends TestCase
{
    public function testFamilyCreationSupportsSearchAndKeepsCurrencyChoicesIndependent(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->expects(self::exactly(6))
            ->method('sendMessage')
            ->willReturnCallback(static function ($chatId, $text, $replyMarkup) use (&$messages): array {
                $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

                return [];
            });
        $translator = $this->translator();
        $step = new FamilyCurrencyStep(
            $telegramClient,
            $translator,
            new CurrencyCatalog(),
            new FamilyCurrencySelectorKeyboard($translator),
        );
        $context = new TelegramUserContext(new User(123456), 'en', 123456, 111);
        $state = new UserInteractionState(123456, 'family_create', 'default_currency');

        $step->renderDefaultCurrency($context);
        $quickButtons = $this->currencyButtons($messages[0]['reply_markup'], CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX);
        self::assertSame(['PLN', 'UAH', 'EUR', 'USD'], array_map(
            static fn(array $button): string => substr($button['callback_data'], strlen(CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX)),
            $quickButtons,
        ));

        $fullList = $step->handle($this->callbackUpdate(CallbackActions::FAMILY_CREATE_CURRENCY_ALL), $context, $state);
        self::assertNotNull($fullList);
        self::assertSame('all', $fullList->data['currency_mode']);
        $firstPageCurrencies = $this->currencyButtons($messages[1]['reply_markup'], CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX);
        self::assertCount(12, $firstPageCurrencies);
        self::assertStringContainsString(' — ', $firstPageCurrencies[0]['text']);

        $secondPage = $step->handle(
            $this->callbackUpdate(CallbackActions::FAMILY_CREATE_CURRENCY_PAGE_PREFIX . '1'),
            $context,
            $fullList,
        );
        self::assertNotNull($secondPage);
        self::assertSame(1, $secondPage->data['currency_page']);
        self::assertCount(12, $this->currencyButtons($messages[2]['reply_markup'], CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX));

        $search = $step->handle($this->callbackUpdate(CallbackActions::FAMILY_CREATE_CURRENCY_SEARCH), $context, $secondPage);
        self::assertNotNull($search);
        self::assertSame('default_currency_search', $search->step);
        $results = $step->handle($this->text('Georgian Lari'), $context, $search);
        self::assertNotNull($results);
        $gelButtons = $this->currencyButtons($messages[4]['reply_markup'], CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX);
        self::assertCount(1, $gelButtons);
        self::assertSame(CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX . 'GEL', $gelButtons[0]['callback_data']);

        $reporting = $step->handle(
            $this->callbackUpdate(CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX . 'GEL'),
            $context,
            $results,
        );
        self::assertNotNull($reporting);
        self::assertSame('reporting_currency', $reporting->step);
        self::assertSame('GEL', $reporting->data['default_currency']);
        self::assertSame('GEL', $reporting->data['reporting_currency']);
        $reportingButtons = $this->currencyButtons($messages[5]['reply_markup'], CallbackActions::FAMILY_CREATE_REP_CURR_PREFIX);
        self::assertSame(['PLN', 'UAH', 'EUR', 'USD', 'GEL'], array_map(
            static fn(array $button): string => substr($button['callback_data'], strlen(CallbackActions::FAMILY_CREATE_REP_CURR_PREFIX)),
            $reportingButtons,
        ));
        self::assertSame('✓ GEL', $reportingButtons[4]['text']);

        $provider = $step->handle(
            $this->callbackUpdate(CallbackActions::FAMILY_CREATE_REP_CURR_PREFIX . 'EUR'),
            $context,
            $reporting,
        );
        self::assertNotNull($provider);
        self::assertSame('provider', $provider->step);
        self::assertSame('GEL', $provider->data['default_currency']);
        self::assertSame('EUR', $provider->data['reporting_currency']);
    }

    public function testFamilySettingsShowsRecentAndFullCurrenciesAndSavesOnlySelectedSetting(): void
    {
        $messages = [];
        $telegramClient = $this->createMock(TelegramApiClientInterface::class);
        $telegramClient->method('sendMessage')->willReturnCallback(static function ($chatId, $text, $replyMarkup) use (&$messages): array {
            $messages[] = ['text' => $text, 'reply_markup' => $replyMarkup];

            return [];
        });
        $messageBus = $this->createMock(MessageBusDispatcherInterface::class);
        $messageBus->expects(self::exactly(4))
            ->method('dispatchQuery')
            ->willReturnCallback(static fn(object $query): mixed => match (true) {
                $query instanceof GetExpenseCurrenciesByLastPurchaseQuery => [
                    new Currency('CAD', 'Canadian dollar'),
                    new Currency('EUR', 'Euro'),
                ],
                $query instanceof GetFamilySettingsQuery => new FamilySettingsView(
                    FamilyId::generate(),
                    'Smiths',
                    'UTC',
                    'UAH',
                    'USD',
                    null,
                    null,
                ),
                default => null,
            });
        $commands = [];
        $messageBus->expects(self::exactly(2))
            ->method('dispatchCommand')
            ->with(self::isInstanceOf(UpdateFamilySettingsCommand::class))
            ->willReturnCallback(static function (UpdateFamilySettingsCommand $command) use (&$commands): void {
                $commands[] = $command;
            });
        $translator = $this->translator();
        $family = Family::create('Smiths', new Timezone('UTC'), new CurrencyCode('UAH'), new CurrencyCode('USD'));
        $context = new TelegramFamilyMemberContext(
            new TelegramUserContext(new User(123456), 'en', 123456, 111),
            FamilySettingsView::fromFamily($family),
        );
        $step = new FamilySettingsCurrencyStep(
            $telegramClient,
            $messageBus,
            $translator,
            new FamilySettingsRenderer($telegramClient, $messageBus, $translator),
            new FamilySettingsCurrencyOptions(new CurrencyCatalog(), $messageBus),
            new FamilyCurrencySelectorKeyboard($translator),
        );

        $quick = $step->handle(
            $this->callbackUpdate(CallbackActions::SETTINGS_FAMILY_EDIT_DEF_CURR),
            $context,
            new UserInteractionState(123456, 'settings_family_edit', 'currency'),
        );
        self::assertNotNull($quick);
        $quickButtons = $this->currencyButtons($messages[0]['reply_markup'], CallbackActions::SETTINGS_FAMILY_SET_DEF_CURR_PREFIX);
        self::assertSame(['CAD', 'EUR', 'PLN', 'UAH', 'USD'], array_map(
            static fn(array $button): string => substr($button['callback_data'], strlen(CallbackActions::SETTINGS_FAMILY_SET_DEF_CURR_PREFIX)),
            $quickButtons,
        ));
        self::assertSame('✓ UAH', $quickButtons[3]['text']);

        $full = $step->handle($this->callbackUpdate(CallbackActions::SETTINGS_FAMILY_CURRENCY_ALL), $context, $quick);
        self::assertNotNull($full);
        self::assertSame('all', $full->data['currency_mode']);
        self::assertCount(12, $this->currencyButtons($messages[1]['reply_markup'], CallbackActions::SETTINGS_FAMILY_SET_DEF_CURR_PREFIX));

        $search = $step->handle($this->callbackUpdate(CallbackActions::SETTINGS_FAMILY_CURRENCY_SEARCH), $context, $full);
        self::assertNotNull($search);
        $results = $step->handle($this->text('Georgian Lari'), $context, $search);
        self::assertNotNull($results);
        $gelButtons = $this->currencyButtons($messages[3]['reply_markup'], CallbackActions::SETTINGS_FAMILY_SET_DEF_CURR_PREFIX);
        self::assertCount(1, $gelButtons);
        self::assertStringContainsString('Georgian Lari', $gelButtons[0]['text']);

        self::assertNull($step->handle(
            $this->callbackUpdate(CallbackActions::SETTINGS_FAMILY_SET_DEF_CURR_PREFIX . 'GEL'),
            $context,
            $results,
        ));
        $reporting = $step->handle(
            $this->callbackUpdate(CallbackActions::SETTINGS_FAMILY_EDIT_REP_CURR),
            $context,
            new UserInteractionState(123456, 'settings_family_edit', 'currency'),
        );
        self::assertNotNull($reporting);
        self::assertNull($step->handle(
            $this->callbackUpdate(CallbackActions::SETTINGS_FAMILY_SET_REP_CURR_PREFIX . 'EUR'),
            $context,
            $reporting,
        ));

        self::assertSame('GEL', $commands[0]->defaultExpenseCurrency);
        self::assertNull($commands[0]->reportingCurrency);
        self::assertNull($commands[1]->defaultExpenseCurrency);
        self::assertSame('EUR', $commands[1]->reportingCurrency);
    }

    private function translator(): TranslatorInterface
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $id): string => $id);

        return $translator;
    }

    private function callbackUpdate(string $data): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 1,
            'callback_query' => ['id' => 'callback', 'data' => $data, 'message' => ['chat' => ['id' => 111]]],
        ]);
    }

    private function text(string $text): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'update_id' => 2,
            'message' => ['message_id' => 10, 'chat' => ['id' => 111], 'text' => $text],
        ]);
    }

    /**
     * @param array{inline_keyboard: list<list<array{text: string, callback_data?: string}>>} $markup
     * @return list<array{text: string, callback_data: string}>
     */
    private function currencyButtons(array $markup, string $prefix): array
    {
        $buttons = [];
        foreach ($markup['inline_keyboard'] as $row) {
            foreach ($row as $button) {
                $callbackData = $button['callback_data'] ?? null;
                if (is_string($callbackData) && str_starts_with($callbackData, $prefix)) {
                    $buttons[] = ['text' => $button['text'], 'callback_data' => $callbackData];
                }
            }
        }

        return $buttons;
    }
}
