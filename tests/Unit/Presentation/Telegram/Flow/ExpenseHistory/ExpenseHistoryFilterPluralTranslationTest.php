<?php

namespace App\Tests\Unit\Presentation\Telegram\Flow\ExpenseHistory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class ExpenseHistoryFilterPluralTranslationTest extends TestCase
{
    #[DataProvider('pluralForms')]
    public function testActiveFilterUsesLocalePluralForms(
        string $locale,
        string $key,
        int $count,
        string $expected,
    ): void {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', dirname(__DIR__, 6) . '/translations/messages.' . $locale . '.yaml', $locale);

        self::assertSame($expected, $translator->trans($key, ['%count%' => $count]));
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function pluralForms(): iterable
    {
        yield 'English one store' => ['en', 'expense.history.filters.store_active', 1, '🏪 1 store selected'];
        yield 'English many stores' => ['en', 'expense.history.filters.store_active', 2, '🏪 2 stores selected'];
        yield 'English one category' => ['en', 'expense.history.filters.category_active', 1, '🏷 1 category selected'];
        yield 'English many categories' => ['en', 'expense.history.filters.category_active', 2, '🏷 2 categories selected'];
        yield 'Ukrainian one store' => ['uk', 'expense.history.filters.store_active', 1, '🏪 Обраний 1 магазин'];
        yield 'Ukrainian few stores' => ['uk', 'expense.history.filters.store_active', 2, '🏪 Обрано 2 магазини'];
        yield 'Ukrainian many stores' => ['uk', 'expense.history.filters.store_active', 5, '🏪 Обрано 5 магазинів'];
        yield 'Ukrainian one category' => ['uk', 'expense.history.filters.category_active', 1, '🏷 Обрана 1 категорія'];
        yield 'Ukrainian few categories' => ['uk', 'expense.history.filters.category_active', 2, '🏷 Обрано 2 категорії'];
        yield 'Ukrainian many categories' => ['uk', 'expense.history.filters.category_active', 5, '🏷 Обрано 5 категорій'];
        yield 'Polish one store' => ['pl', 'expense.history.filters.store_active', 1, '🏪 Wybrano 1 sklep'];
        yield 'Polish few stores' => ['pl', 'expense.history.filters.store_active', 2, '🏪 Wybrano 2 sklepy'];
        yield 'Polish many stores' => ['pl', 'expense.history.filters.store_active', 5, '🏪 Wybrano 5 sklepów'];
        yield 'Polish one category' => ['pl', 'expense.history.filters.category_active', 1, '🏷 Wybrano 1 kategorię'];
        yield 'Polish few categories' => ['pl', 'expense.history.filters.category_active', 2, '🏷 Wybrano 2 kategorie'];
        yield 'Polish many categories' => ['pl', 'expense.history.filters.category_active', 5, '🏷 Wybrano 5 kategorii'];
        yield 'Russian one store' => ['ru', 'expense.history.filters.store_active', 1, '🏪 Выбран 1 магазин'];
        yield 'Russian few stores' => ['ru', 'expense.history.filters.store_active', 2, '🏪 Выбрано 2 магазина'];
        yield 'Russian many stores' => ['ru', 'expense.history.filters.store_active', 5, '🏪 Выбрано 5 магазинов'];
        yield 'Russian one category' => ['ru', 'expense.history.filters.category_active', 1, '🏷 Выбрана 1 категория'];
        yield 'Russian few categories' => ['ru', 'expense.history.filters.category_active', 2, '🏷 Выбрано 2 категории'];
        yield 'Russian many categories' => ['ru', 'expense.history.filters.category_active', 5, '🏷 Выбрано 5 категорий'];
    }
}
