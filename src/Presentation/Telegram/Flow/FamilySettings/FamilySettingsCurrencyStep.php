<?php

namespace App\Presentation\Telegram\Flow\FamilySettings;

use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Application\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Family\Application\Command\UpdateFamilySettingsCommand;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Keyboard\FamilyCurrencySelectorKeyboard;
use App\Presentation\Telegram\Keyboard\FamilyCurrencySelectorPage;
use App\Presentation\Telegram\TelegramUpdateIdempotencyKey;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FamilySettingsCurrencyStep implements FamilySettingsStepInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private MessageBusDispatcherInterface $messageBusDispatcher,
        private TranslatorInterface $translator,
        private FamilySettingsRenderer $familySettingsRenderer,
        private FamilySettingsCurrencyOptions $currencyOptions,
        private FamilyCurrencySelectorKeyboard $currencyKeyboard,
    ) {}

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        UserInteractionState $state,
    ): ?UserInteractionState {
        $callbackData = $update->callbackData;
        if ($callbackData === CallbackActions::SETTINGS_FAMILY_EDIT_DEF_CURR) {
            return $this->startSelector($context, 'default_expense_currency');
        }
        if ($callbackData === CallbackActions::SETTINGS_FAMILY_EDIT_REP_CURR) {
            return $this->startSelector($context, 'reporting_currency');
        }
        if ($state->step !== 'currency') {
            return null;
        }

        $data = $state->data;
        $field = $this->selectorField($data);
        if ($field === null) {
            return null;
        }
        $mode = $this->currencyMode($data);

        if ($mode === 'search' && $update->text !== null && !str_starts_with($update->text, '/')) {
            return $this->handleSearchText($update, $context, $data);
        }

        return $this->handleCallback($update, $context, $state, $data, $field, $mode);
    }

    /** @param array<string, mixed> $data */
    private function handleSearchText(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        array $data,
    ): UserInteractionState {
        $query = trim((string) $update->text);
        $data['currency_query'] = $query === '' ? null : $query;
        $data['currency_page'] = 0;

        return $this->renderCurrencySelector($context, $data);
    }

    /** @param array<string, mixed> $data */
    private function handleCallback(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        UserInteractionState $state,
        array $data,
        string $field,
        string $mode,
    ): ?UserInteractionState {
        $callbackData = $update->callbackData;
        $navigationState = $this->handleNavigation($context, $data, $callbackData, $mode);
        if ($navigationState !== null) {
            return $navigationState;
        }

        return $this->selectCurrency($update, $context, $field, $callbackData, $state);
    }

    /** @param array<string, mixed> $data */
    private function handleNavigation(
        TelegramFamilyMemberContext $context,
        array $data,
        ?string $callbackData,
        string $mode,
    ): ?UserInteractionState {
        if ($callbackData === CallbackActions::SETTINGS_FAMILY_CURRENCY_SEARCH) {
            return $this->startSearch($context, $mode, $data);
        }
        if ($callbackData === CallbackActions::SETTINGS_FAMILY_CURRENCY_SEARCH_BACK) {
            return $this->returnFromSearch($context, $data);
        }
        if ($callbackData === CallbackActions::SETTINGS_FAMILY_CURRENCY_ALL) {
            $data['currency_mode'] = 'all';
            $data['currency_page'] = 0;
            return $this->renderCurrencySelector($context, $data);
        }
        if ($callbackData === CallbackActions::SETTINGS_FAMILY_CURRENCY_BACK) {
            $data['currency_mode'] = 'quick';
            $data['currency_page'] = 0;
            return $this->renderCurrencySelector($context, $data);
        }
        if ($callbackData !== null && str_starts_with($callbackData, CallbackActions::SETTINGS_FAMILY_CURRENCY_PAGE_PREFIX)) {
            $data['currency_page'] = $this->pageFromCallback($callbackData);
            return $this->renderCurrencySelector($context, $data);
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function startSearch(
        TelegramFamilyMemberContext $context,
        string $mode,
        array $data,
    ): UserInteractionState {
        $data['currency_search_origin'] = $mode === 'search' ? ($data['currency_search_origin'] ?? 'quick') : $mode;
        $data['currency_mode'] = 'search';
        $data['currency_query'] = null;
        $data['currency_page'] = 0;

        return $this->renderCurrencySelector($context, $data);
    }

    /** @param array<string, mixed> $data */
    private function returnFromSearch(TelegramFamilyMemberContext $context, array $data): UserInteractionState
    {
        $origin = $data['currency_search_origin'] ?? 'quick';
        $data['currency_mode'] = in_array($origin, ['quick', 'all'], true) ? $origin : 'quick';
        $data['currency_page'] = 0;
        unset($data['currency_query'], $data['currency_search_origin']);

        return $this->renderCurrencySelector($context, $data);
    }

    private function pageFromCallback(string $callbackData): int
    {
        $page = substr($callbackData, strlen(CallbackActions::SETTINGS_FAMILY_CURRENCY_PAGE_PREFIX));

        return ctype_digit($page) ? (int) $page : 0;
    }

    private function setCurrency(
        int $updateId,
        TelegramFamilyMemberContext $context,
        ?string $defaultExpenseCurrency = null,
        ?string $reportingCurrency = null,
    ): void {
        $this->messageBusDispatcher->dispatchCommand(new UpdateFamilySettingsCommand(
            familyId: $context->activeFamily->familyId,
            defaultExpenseCurrency: $defaultExpenseCurrency,
            reportingCurrency: $reportingCurrency,
            userId: $context->user->getId(),
            idempotencyKey: TelegramUpdateIdempotencyKey::forUpdate($updateId, 'family.settings.update'),
        ));

        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->translator->trans('settings.saved'),
        );
        $this->familySettingsRenderer->render($context);
    }

    private function startSelector(TelegramFamilyMemberContext $context, string $field): UserInteractionState
    {
        return $this->renderCurrencySelector($context, [
            'currency_field' => $field,
            'currency_mode' => 'quick',
            'currency_page' => 0,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function renderCurrencySelector(TelegramFamilyMemberContext $context, array $data): UserInteractionState
    {
        $field = $this->selectorField($data);
        if ($field === null) {
            throw new \LogicException('The family currency selector has no target field.');
        }

        $mode = $this->currencyMode($data);
        $selectedCurrency = $this->selectedCurrency($context, $field);
        $page = $this->buildCurrencyPage($context, $field, $mode, $selectedCurrency, $data);

        $data['currency_mode'] = $mode;
        $data['currency_page'] = $page->page;
        $this->telegramClient->sendMessage(
            chatId: $context->chatId,
            text: $this->selectorPrompt($mode, $data, $page),
            replyMarkup: $page->keyboard,
        );

        return new UserInteractionState($context->telegramUserId, 'settings_family_edit', 'currency', $data);
    }

    /** @param array<string, mixed> $data */
    private function buildCurrencyPage(
        TelegramFamilyMemberContext $context,
        string $field,
        string $mode,
        string $selectedCurrency,
        array $data,
    ): FamilyCurrencySelectorPage {
        $selectionPrefix = $field === 'default_expense_currency'
            ? CallbackActions::SETTINGS_FAMILY_SET_DEF_CURR_PREFIX
            : CallbackActions::SETTINGS_FAMILY_SET_REP_CURR_PREFIX;

        return $this->currencyKeyboard->build(
            currencies: $this->currencyOptions->forSelector(
                $context,
                $mode,
                $selectedCurrency,
                is_string($data['currency_query'] ?? null) ? $data['currency_query'] : null,
            ),
            selectedCurrency: $selectedCurrency,
            requestedPage: (int) ($data['currency_page'] ?? 0),
            selectionPrefix: $selectionPrefix,
            pagePrefix: CallbackActions::SETTINGS_FAMILY_CURRENCY_PAGE_PREFIX,
            allCurrenciesCallback: $mode === 'quick' ? CallbackActions::SETTINGS_FAMILY_CURRENCY_ALL : null,
            searchCallback: CallbackActions::SETTINGS_FAMILY_CURRENCY_SEARCH,
            backCallback: $this->backCallback($mode),
            cancelCallback: null,
            showLocalizedNames: $mode !== 'quick',
        );
    }

    private function backCallback(string $mode): string
    {
        return match ($mode) {
            'all' => CallbackActions::SETTINGS_FAMILY_CURRENCY_BACK,
            'search' => CallbackActions::SETTINGS_FAMILY_CURRENCY_SEARCH_BACK,
            default => CallbackActions::SETTINGS_FAMILY_VIEW,
        };
    }

    /** @param array<string, mixed> $data */
    private function selectorPrompt(
        string $mode,
        array $data,
        FamilyCurrencySelectorPage $page,
    ): string {
        if ($mode !== 'search') {
            $text = $this->translator->trans('settings.prompt_select_currency');
        } elseif (($data['currency_query'] ?? null) === null) {
            $text = $this->translator->trans('selector.search_prompt');
        } else {
            $text = $this->translator->trans($page->hasResults ? 'selector.search_results' : 'selector.no_results');
        }

        if ($page->totalPages > 1) {
            $text .= "\n" . $this->translator->trans('selector.page', [
                '%{current}' => $page->page + 1,
                '%{total}' => $page->totalPages,
            ]);
        }

        return $text;
    }

    private function selectCurrency(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        string $field,
        ?string $callbackData,
        UserInteractionState $state,
    ): ?UserInteractionState {
        $prefix = $field === 'default_expense_currency'
            ? CallbackActions::SETTINGS_FAMILY_SET_DEF_CURR_PREFIX
            : CallbackActions::SETTINGS_FAMILY_SET_REP_CURR_PREFIX;
        if ($callbackData === null || !str_starts_with($callbackData, $prefix)) {
            return $state;
        }

        try {
            $currency = CurrencyCode::fromString(substr($callbackData, strlen($prefix)));
        } catch (InvalidValueException) {
            return $state;
        }

        if ($field === 'default_expense_currency') {
            $this->setCurrency($update->updateId, $context, defaultExpenseCurrency: $currency->value);
        } else {
            $this->setCurrency($update->updateId, $context, reportingCurrency: $currency->value);
        }

        return null;
    }

    private function selectedCurrency(TelegramFamilyMemberContext $context, string $field): string
    {
        return $field === 'default_expense_currency'
            ? $context->activeFamily->defaultExpenseCurrency
            : $context->activeFamily->reportingCurrency;
    }

    /** @param array<string, mixed> $data */
    private function selectorField(array $data): ?string
    {
        $field = $data['currency_field'] ?? null;

        return in_array($field, ['default_expense_currency', 'reporting_currency'], true) ? $field : null;
    }

    /** @param array<string, mixed> $data */
    private function currencyMode(array $data): string
    {
        $mode = $data['currency_mode'] ?? null;

        return in_array($mode, ['quick', 'all', 'search'], true) ? $mode : 'quick';
    }
}
