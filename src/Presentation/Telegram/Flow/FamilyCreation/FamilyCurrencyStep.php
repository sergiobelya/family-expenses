<?php

namespace App\Presentation\Telegram\Flow\FamilyCreation;

use App\Core\Application\Currency;
use App\Core\Application\CurrencyCatalog;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use App\Presentation\Telegram\Flow\Expense\ExpenseCurrencyOptions;
use App\Presentation\Telegram\Keyboard\FamilyCurrencySelectorKeyboard;
use App\Presentation\Telegram\Keyboard\FamilyCurrencySelectorPage;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FamilyCurrencyStep implements FamilyCreationStepInterface
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private CurrencyCatalog $currencyCatalog,
        private FamilyCurrencySelectorKeyboard $currencyKeyboard,
    ) {}

    #[\Override]
    public function handle(
        TelegramUpdate $update,
        TelegramUserContext $context,
        UserInteractionState $state,
    ): ?UserInteractionState {
        $field = $this->currencyField($state->step);
        if ($field === null) {
            return null;
        }

        if ($this->isSearchStep($state->step) && $update->text !== null && !str_starts_with($update->text, '/')) {
            return $this->handleSearchText($update, $context, $state);
        }

        return $this->handleCallback($update, $context, $state, $field);
    }

    private function handleSearchText(
        TelegramUpdate $update,
        TelegramUserContext $context,
        UserInteractionState $state,
    ): UserInteractionState {
        $query = trim((string) $update->text);
        $data = $state->data;
        $data['currency_query'] = $query === '' ? null : $query;
        $data['currency_page'] = 0;

        return $this->renderCurrencySelector($context, $state->step, $data);
    }

    private function handleCallback(
        TelegramUpdate $update,
        TelegramUserContext $context,
        UserInteractionState $state,
        string $field,
    ): ?UserInteractionState {
        $data = $state->data;
        $callbackData = $update->callbackData;
        $listAction = $this->handleListAction($context, $state, $field, $callbackData, $data);
        if ($listAction !== null) {
            return $listAction;
        }

        return $this->selectCurrency($context, $field, $callbackData, $data);
    }

    /** @param array<string, mixed> $data */
    private function handleListAction(
        TelegramUserContext $context,
        UserInteractionState $state,
        string $field,
        ?string $callbackData,
        array $data,
    ): ?UserInteractionState {
        if ($callbackData === CallbackActions::FAMILY_CREATE_CURRENCY_SEARCH) {
            return $this->startSearch($context, $field, $data);
        }
        if ($callbackData === CallbackActions::FAMILY_CREATE_CURRENCY_SEARCH_BACK) {
            return $this->returnFromSearch($context, $field, $data);
        }
        if ($callbackData === CallbackActions::FAMILY_CREATE_CURRENCY_ALL) {
            $data['currency_mode'] = 'all';
            $data['currency_page'] = 0;
            return $this->renderCurrencySelector($context, $field, $data);
        }
        if ($callbackData === CallbackActions::FAMILY_CREATE_CURRENCY_BACK) {
            $data['currency_mode'] = 'quick';
            $data['currency_page'] = 0;
            return $this->renderCurrencySelector($context, $field, $data);
        }
        if ($callbackData !== null && str_starts_with($callbackData, CallbackActions::FAMILY_CREATE_CURRENCY_PAGE_PREFIX)) {
            $data['currency_page'] = $this->pageFromCallback($callbackData);
            return $this->renderCurrencySelector($context, $state->step, $data);
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function startSearch(TelegramUserContext $context, string $field, array $data): UserInteractionState
    {
        $mode = $this->currencyMode($data);
        $data['currency_search_origin'] = $mode === 'search' ? ($data['currency_search_origin'] ?? 'quick') : $mode;
        $data['currency_mode'] = 'search';
        $data['currency_query'] = null;
        $data['currency_page'] = 0;

        return $this->renderCurrencySelector($context, $field . '_search', $data);
    }

    /** @param array<string, mixed> $data */
    private function returnFromSearch(TelegramUserContext $context, string $field, array $data): UserInteractionState
    {
        $data['currency_mode'] = $data['currency_search_origin'] ?? 'quick';
        $data['currency_page'] = 0;
        unset($data['currency_query'], $data['currency_search_origin']);

        return $this->renderCurrencySelector($context, $field, $data);
    }

    /** @param array<string, mixed> $data */
    private function selectCurrency(
        TelegramUserContext $context,
        string $field,
        ?string $callbackData,
        array $data,
    ): ?UserInteractionState {
        $selectionPrefix = $field === 'default_currency'
            ? CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX
            : CallbackActions::FAMILY_CREATE_REP_CURR_PREFIX;
        $currency = $this->currencyFromCallback($callbackData, $selectionPrefix);
        if ($currency === null) {
            return null;
        }

        $data[$field] = $currency->value;
        $data['currency_mode'] = 'quick';
        $data['currency_page'] = 0;
        unset($data['currency_query'], $data['currency_search_origin']);

        if ($field === 'default_currency') {
            $data['reporting_currency'] ??= $currency->value;

            return $this->renderCurrencySelector($context, 'reporting_currency', $data);
        }

        return new UserInteractionState($context->telegramUserId, 'family_create', 'provider', $data);
    }

    private function currencyFromCallback(?string $callbackData, string $selectionPrefix): ?CurrencyCode
    {
        if ($callbackData === null || !str_starts_with($callbackData, $selectionPrefix)) {
            return null;
        }

        try {
            return CurrencyCode::fromString(substr($callbackData, strlen($selectionPrefix)));
        } catch (InvalidValueException) {
            return null;
        }
    }

    private function pageFromCallback(string $callbackData): int
    {
        $page = substr($callbackData, strlen(CallbackActions::FAMILY_CREATE_CURRENCY_PAGE_PREFIX));

        return ctype_digit($page) ? (int) $page : 0;
    }

    public function renderDefaultCurrency(TelegramUserContext $context): void
    {
        $this->renderCurrencySelector($context, 'default_currency', []);
    }

    /** @param array<string, mixed> $data */
    private function renderCurrencySelector(
        TelegramUserContext $context,
        string $step,
        array $data,
    ): UserInteractionState {
        $field = $this->currencyField($step);
        if ($field === null) {
            throw new \LogicException('The family currency selector requires a currency step.');
        }

        $mode = $this->currencyMode($data);
        $page = $this->buildCurrencyPage($context, $field, $mode, $data);
        $data['currency_mode'] = $mode;
        $data['currency_page'] = $page->page;
        $this->sendCurrencySelector($context, $field, $mode, $data, $page);

        return new UserInteractionState($context->telegramUserId, 'family_create', $step, $data);
    }

    /** @param array<string, mixed> $data */
    private function buildCurrencyPage(
        TelegramUserContext $context,
        string $field,
        string $mode,
        array $data,
    ): FamilyCurrencySelectorPage {
        $selectionPrefix = $field === 'default_currency'
            ? CallbackActions::FAMILY_CREATE_DEF_CURR_PREFIX
            : CallbackActions::FAMILY_CREATE_REP_CURR_PREFIX;

        return $this->currencyKeyboard->build(
            currencies: $this->currencies($context->language, $mode, $field, $data),
            selectedCurrency: isset($data[$field]) && is_string($data[$field]) ? $data[$field] : null,
            requestedPage: (int) ($data['currency_page'] ?? 0),
            selectionPrefix: $selectionPrefix,
            pagePrefix: CallbackActions::FAMILY_CREATE_CURRENCY_PAGE_PREFIX,
            allCurrenciesCallback: $mode === 'quick' ? CallbackActions::FAMILY_CREATE_CURRENCY_ALL : null,
            searchCallback: CallbackActions::FAMILY_CREATE_CURRENCY_SEARCH,
            backCallback: $this->backCallback($mode),
            cancelCallback: $mode === 'quick' ? null : CallbackActions::FAMILY_CREATE_CANCEL,
            showLocalizedNames: $mode !== 'quick',
        );
    }

    private function backCallback(string $mode): string
    {
        return match ($mode) {
            'all' => CallbackActions::FAMILY_CREATE_CURRENCY_BACK,
            'search' => CallbackActions::FAMILY_CREATE_CURRENCY_SEARCH_BACK,
            default => CallbackActions::FAMILY_CREATE_CANCEL,
        };
    }

    /** @param array<string, mixed> $data */
    private function sendCurrencySelector(
        TelegramUserContext $context,
        string $field,
        string $mode,
        array $data,
        FamilyCurrencySelectorPage $page,
    ): void {
        $text = $this->prompt($field, $mode, $data, $page);
        if ($page->totalPages > 1) {
            $text .= "\n" . $this->translator->trans('selector.page', [
                '%{current}' => $page->page + 1,
                '%{total}' => $page->totalPages,
            ]);
        }

        $this->telegramClient->sendMessage(chatId: $context->chatId, text: $text, replyMarkup: $page->keyboard);
    }

    /** @param array<string, mixed> $data */
    private function prompt(
        string $field,
        string $mode,
        array $data,
        FamilyCurrencySelectorPage $page,
    ): string {
        if ($mode === 'search') {
            if (($data['currency_query'] ?? null) === null) {
                return $this->translator->trans('selector.search_prompt');
            }

            return $page->hasResults
                ? $this->translator->trans('selector.search_results')
                : $this->translator->trans('selector.no_results');
        }

        return $this->translator->trans($field === 'default_currency'
            ? 'family.create.step_default_currency'
            : 'family.create.step_reporting_currency');
    }

    /** @param array<string, mixed> $data
     *  @return list<Currency>
     */
    private function currencies(string $locale, string $mode, string $field, array $data): array
    {
        if ($mode === 'all') {
            return $this->currencyCatalog->all($locale);
        }
        if ($mode === 'search') {
            $query = $data['currency_query'] ?? null;

            return is_string($query) && $query !== '' ? $this->currencyCatalog->search($query, $locale) : [];
        }

        $selectedCurrency = $data[$field] ?? null;
        $codes = is_string($selectedCurrency)
            ? ExpenseCurrencyOptions::forDraft($selectedCurrency, [])
            : ExpenseCurrencyOptions::QUICK_CURRENCIES;

        return $this->currencyCatalog->forCodes(array_map(
            static fn(string $code): CurrencyCode => CurrencyCode::fromString($code),
            $codes,
        ), $locale);
    }

    private function currencyField(string $step): ?string
    {
        return match ($step) {
            'default_currency', 'default_currency_search' => 'default_currency',
            'reporting_currency', 'reporting_currency_search' => 'reporting_currency',
            default => null,
        };
    }

    private function isSearchStep(string $step): bool
    {
        return str_ends_with($step, '_search');
    }

    /** @param array<string, mixed> $data */
    private function currencyMode(array $data): string
    {
        $mode = $data['currency_mode'] ?? null;

        return in_array($mode, ['quick', 'all', 'search'], true) ? $mode : 'quick';
    }
}
