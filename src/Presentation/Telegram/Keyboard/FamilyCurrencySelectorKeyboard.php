<?php

namespace App\Presentation\Telegram\Keyboard;

use App\Core\Application\Currency;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FamilyCurrencySelectorKeyboard
{
    private const int CURRENCIES_PER_PAGE = 12;
    private const int CURRENCIES_PER_ROW = 4;

    public function __construct(private TranslatorInterface $translator) {}

    /**
     * @param list<Currency> $currencies
     */
    public function build(
        array $currencies,
        ?string $selectedCurrency,
        int $requestedPage,
        string $selectionPrefix,
        string $pagePrefix,
        ?string $allCurrenciesCallback,
        string $searchCallback,
        string $backCallback,
        ?string $cancelCallback,
        bool $showLocalizedNames,
    ): FamilyCurrencySelectorPage {
        $totalPages = max(1, (int) ceil(count($currencies) / self::CURRENCIES_PER_PAGE));
        $page = min(max($requestedPage, 0), $totalPages - 1);
        $pageCurrencies = array_slice($currencies, $page * self::CURRENCIES_PER_PAGE, self::CURRENCIES_PER_PAGE);
        $builder = new InlineKeyboardBuilder();

        foreach ($pageCurrencies as $index => $currency) {
            $label = $currency->code;
            if ($showLocalizedNames) {
                $label .= ' — ' . $currency->localizedName;
            }
            if ($currency->code === $selectedCurrency) {
                $label = '✓ ' . $label;
            }

            $builder->button($label, $selectionPrefix . $currency->code);
            if ($showLocalizedNames || ($index + 1) % self::CURRENCIES_PER_ROW === 0) {
                $builder->row();
            }
        }
        $builder->row();

        if ($page > 0) {
            $builder->button($this->translator->trans('selector.previous'), $pagePrefix . ($page - 1));
        }
        if ($page + 1 < $totalPages) {
            $builder->button($this->translator->trans('selector.next'), $pagePrefix . ($page + 1));
        }
        $builder->row();

        if ($allCurrenciesCallback !== null) {
            $builder->button(
                $this->translator->trans('selector.all_currencies'),
                $allCurrenciesCallback,
            );
        }
        $builder->button($this->translator->trans('selector.search'), $searchCallback);
        $builder->row();
        $builder->button($this->translator->trans('common.back'), $backCallback);
        if ($cancelCallback !== null) {
            $builder->button($this->translator->trans('common.cancel'), $cancelCallback);
        }

        return new FamilyCurrencySelectorPage(
            $builder->toArray(),
            $page,
            $totalPages,
            $currencies !== [],
        );
    }
}
