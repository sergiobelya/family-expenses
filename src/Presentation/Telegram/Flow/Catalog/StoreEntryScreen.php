<?php

namespace App\Presentation\Telegram\Flow\Catalog;

use App\Catalog\Application\Command\DeleteStoreCommand;
use App\Catalog\Application\Query\GetStoreQuery;
use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Application\Query\ListStoreAliasesQuery;
use App\Catalog\Application\Query\ListStoresQuery;
use App\Catalog\Application\Query\SearchStoresQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\Entity\StoreAlias;
use App\Catalog\Domain\Exception\CatalogEntryNotFoundException;
use App\Core\Domain\ValueObject\StoreId;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Uid\Uuid;

final class StoreEntryScreen implements CatalogEntryScreen
{
    private StoreNameInputHandler $nameInput;

    public function __construct(
        private CatalogFlowUtils $utils,
        private MapExceptionToTranslatableMessage $exceptionToTranslation,
        private ?StoreCreationReturnObserverInterface $storeCreationReturnObserver = null,
    ) {
        $this->nameInput = new StoreNameInputHandler(
            $this->utils,
            $this->exceptionToTranslation,
            $this->getListCallback(),
            $this->storeCreationReturnObserver,
        );
    }

    #[\Override]
    public function renderList(TelegramFamilyMemberContext $context, int $page, ?string $notice = null): void
    {
        $familyId = $context->activeFamily->familyId;
        $state = $this->utils->getState($context);
        /** @var Store[] $allEntries */
        $allEntries = $this->utils->runQuery(new ListStoresQuery($familyId, $context->user->getId()));
        $total = count($allEntries);
        $start = $page * CatalogFlowUtils::PAGE_SIZE;
        $entries = array_slice($allEntries, $start, CatalogFlowUtils::PAGE_SIZE);

        $text = $this->buildListText($context, $entries, $notice);
        $keyboard = $this->buildListKeyboard($entries, $page, $start, $total);

        $this->utils->setState($this->utils->newState($context, 'list', ['type' => 'store', 'page' => $page]));
        $this->utils->render($context, $text, $keyboard, $state);
    }

    /**
     * @param Store[] $entries
     */
    private function buildListText(TelegramFamilyMemberContext $context, array $entries, ?string $notice): string
    {
        $text = '<b>' . $this->utils->trans('catalog.stores_title') . '</b> · 👪 <b>'
            . $this->utils->escape($context->activeFamily->name) . '</b>';
        if ($notice !== null) {
            $text .= "\n\n" . $this->utils->trans($notice);
        }
        if ($entries === []) {
            $text .= "\n\n" . $this->utils->trans('catalog.stores_empty');
        } else {
            $categories = $this->buildCategoryMap($context);
            foreach ($entries as $entry) {
                $text .= "\n• " . $this->utils->escape((string) $entry->getName());
                if ($entry->getDefaultCategoryId() !== null) {
                    $categoryName = $categories[(string) $entry->getDefaultCategoryId()] ?? null;
                    if ($categoryName !== null) {
                        $text .= ' — ' . $this->utils->escape($categoryName);
                    }
                }
            }
        }
        return $text;
    }

    /**
     * @return array<string, string>
     */
    private function buildCategoryMap(TelegramFamilyMemberContext $context): array
    {
        $categories = [];
        foreach ($this->listCategories($context) as $category) {
            $categories[(string) $category->getId()] = (string) $category->getName();
        }
        return $categories;
    }

    /** @return Category[] */
    private function listCategories(TelegramFamilyMemberContext $context): array
    {
        /** @var Category[] $categories */
        $categories = $this->utils->runQuery(new ListCategoriesQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));

        return $categories;
    }

    /**
     * @param Store[] $entries
     * @return array<string, mixed>
     */
    private function buildListKeyboard(array $entries, int $page, int $start, int $total): array
    {
        $builder = new InlineKeyboardBuilder();
        $builder->button(
            $this->utils->trans('catalog.add'),
            CallbackActions::CATALOG_PREFIX . 'add:store',
        )->button($this->utils->trans('catalog.search'), CallbackActions::CATALOG_SEARCH_PREFIX . 'store')->row();
        foreach (array_chunk($entries, 2) as $row) {
            foreach ($row as $entry) {
                $builder->button(
                    $this->utils->escapeButton((string) $entry->getName()),
                    CallbackActions::CATALOG_PREFIX . 'select:store:' . $entry->getId(),
                );
            }
            $builder->row();
        }
        if ($page > 0) {
            $builder->button($this->utils->trans('selector.previous'), sprintf('%sstore:%d', CallbackActions::CATALOG_PAGE_PREFIX, $page - 1));
        }
        if ($start + CatalogFlowUtils::PAGE_SIZE < $total) {
            $builder->button($this->utils->trans('selector.next'), sprintf('%sstore:%d', CallbackActions::CATALOG_PAGE_PREFIX, $page + 1));
        }
        if ($page > 0 || $start + CatalogFlowUtils::PAGE_SIZE < $total) {
            $builder->row();
        }
        return $builder->toArray();
    }

    #[\Override]
    public function renderDetails(TelegramFamilyMemberContext $context, Uuid $id, ?string $notice = null): void
    {
        $familyId = $context->activeFamily->familyId;
        $state = $this->utils->getState($context);
        $returnContext = $state?->data['expense_return_context'] ?? null;
        $entry = $this->getStore($context, new StoreId($id));
        if ($entry === null) {
            $this->renderList($context, 0, 'catalog.unavailable');
            return;
        }
        $categories = $this->buildCategoryMap($context);
        $default = $entry->getDefaultCategoryId() === null
            ? $this->utils->trans('catalog.none')
            : $this->utils->escape($categories[(string) $entry->getDefaultCategoryId()] ?? $this->utils->trans('catalog.unavailable'));
        /** @var StoreAlias[] $storeAliases */
        $storeAliases = $this->utils->runQuery(new ListStoreAliasesQuery(
            $familyId,
            $context->user->getId(),
            new StoreId($id),
        ));
        $aliases = array_map(
            fn(StoreAlias $alias): string => $this->utils->escape((string) $alias->getName()),
            $storeAliases,
        );
        $text = '<b>' . $this->utils->escape((string) $entry->getName()) . '</b>' . "\n"
            . $this->utils->trans('catalog.default_category') . ': ' . $default . "\n"
            . $this->utils->trans('catalog.aliases') . ': ' . ($aliases === [] ? $this->utils->trans('catalog.none') : implode(', ', $aliases));
        $builder = new InlineKeyboardBuilder()
            ->button($this->utils->trans('catalog.rename'), CallbackActions::CATALOG_RENAME_PREFIX . 'store:' . $id)->row()
            ->button($this->utils->trans('catalog.default_category'), CallbackActions::CATALOG_DEFAULT_CATEGORY_OPEN_PREFIX . $id)->row()
            ->button($this->utils->trans('catalog.aliases'), CallbackActions::CATALOG_ALIASES_PREFIX . $id)->row()
            ->button($this->utils->trans('catalog.delete'), CallbackActions::CATALOG_PREFIX . 'confirm:store:' . $id)->row()
            ->button($this->utils->trans('common.back'), CallbackActions::CATALOG_PREFIX . 'list:store');
        $stateData = ['store_id' => (string) $id];
        if (is_array($returnContext)) {
            $stateData['expense_return_context'] = $returnContext;
            $builder->row()->button(
                $this->utils->trans('expense.add.draft.return'),
                CallbackActions::CATALOG_RETURN_PREFIX . 'expense',
            );
        }
        $this->utils->setState($this->utils->newState($context, 'store_details', $stateData));
        if ($notice !== null) {
            $text .= "\n\n" . $this->utils->trans($notice);
        }
        $this->utils->render($context, $text, $builder->toArray());
    }

    #[\Override]
    public function renderDeleteConfirmation(TelegramFamilyMemberContext $context, Uuid $id): void
    {
        $entry = $this->getStore($context, new StoreId($id));
        if ($entry === null) {
            $this->renderList($context, 0, 'catalog.unavailable');
            return;
        }
        $this->utils->setState($this->utils->newState($context, 'delete_confirmation', [
            'type' => 'store',
            'id' => (string) $id,
        ]));
        $builder = new InlineKeyboardBuilder()
            ->button($this->utils->trans('catalog.confirm_delete'), CallbackActions::CATALOG_DELETE_PREFIX . 'store:' . $id)->row()
            ->button($this->utils->trans('catalog.keep'), CallbackActions::CATALOG_PREFIX . 'select:store:' . $id);
        $this->utils->render(
            $context,
            $this->utils->trans('catalog.delete_confirmation', ['%{name}' => $this->utils->escape((string) $entry->getName())]),
            $builder->toArray(),
        );
    }

    #[\Override]
    public function deleteEntry(TelegramFamilyMemberContext $context, Uuid $id): void
    {
        $familyId = $context->activeFamily->familyId;
        try {
            $this->utils->runCommand(new DeleteStoreCommand($familyId, new StoreId($id), $context->user->getId()));
        } catch (CatalogEntryNotFoundException|HandlerFailedException $exception) {
            if (
                $exception instanceof HandlerFailedException
                && $exception->getWrappedExceptions(CatalogEntryNotFoundException::class, true) === []
            ) {
                throw $exception;
            }

            $this->renderList($context, 0, 'catalog.unavailable');
            return;
        }
        $this->renderList($context, 0, 'catalog.store_deleted');
    }

    /** @param array<string, mixed>|null $expenseReturnContext */
    #[\Override]
    public function startNameInput(
        TelegramFamilyMemberContext $context,
        string $operation,
        ?Uuid $id = null,
        ?string $returnStoreId = null,
        ?string $prefill = null,
        ?array $expenseReturnContext = null,
    ): void {
        $value = $prefill ?? '';
        if ($id !== null) {
            $entry = $this->getStore($context, new StoreId($id));
            if ($entry === null) {
                $this->renderList($context, 0, 'catalog.unavailable');
                return;
            }
            $value = (string) $entry->getName();
        }
        $data = [
            'type' => 'store',
            'operation' => $operation,
            'value' => $value,
        ];
        if ($id !== null) {
            $data['id'] = (string) $id;
        }
        if ($returnStoreId !== null) {
            $data['return_store_id'] = $returnStoreId;
        }
        if ($expenseReturnContext !== null) {
            $data['expense_return_context'] = $expenseReturnContext;
        }
        $this->utils->setState($this->utils->newState($context, 'store_name', $data));
        $prompt = $this->utils->namePrompt($value);
        if (
            $expenseReturnContext !== null
            && isset($expenseReturnContext['pause_message'])
            && is_string($expenseReturnContext['pause_message'])
        ) {
            $prompt = $expenseReturnContext['pause_message'] . "\n\n" . $prompt;
        }
        $this->utils->render($context, $prompt, $this->utils->formKeyboard($this->getListCallback()));
    }

    #[\Override]
    public function processNameInput(
        TelegramFamilyMemberContext $context,
        array $data,
        string $value,
        bool $similarityConfirmed = false,
    ): void {
        $this->nameInput->process(
            $context,
            $data,
            $value,
            fn(TelegramFamilyMemberContext $ctx, int $page, ?string $notice) => $this->renderList($ctx, $page, $notice),
            fn(TelegramFamilyMemberContext $ctx, Uuid $id, ?string $notice) => $this->renderDetails($ctx, $id, $notice),
            $similarityConfirmed,
        );
    }

    #[\Override]
    public function startSearch(TelegramFamilyMemberContext $context): void
    {
        $this->utils->setState($this->utils->newState($context, 'search', [
            'type' => 'store',
        ]));
        $this->utils->render(
            $context,
            $this->utils->trans('catalog.search_prompt'),
            $this->utils->formKeyboard(CallbackActions::CATALOG_PREFIX . 'list:store'),
        );
    }

    #[\Override]
    public function searchAndRender(TelegramFamilyMemberContext $context, string $query): void
    {
        /** @var Store[] $results */
        $results = $this->utils->runQuery(new SearchStoresQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $query,
        ));
        $this->renderSearchResults($context, $query, $results);
    }

    private function getStore(TelegramFamilyMemberContext $context, StoreId $storeId): ?Store
    {
        /** @var Store|null $store */
        $store = $this->utils->runQuery(new GetStoreQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $storeId,
        ));

        return $store;
    }

    /**
     * @param Store[] $results
     */
    private function renderSearchResults(
        TelegramFamilyMemberContext $context,
        string $query,
        array $results,
    ): void {
        $text = '<b>' . $this->utils->trans('catalog.search_results', ['%{query}' => $this->utils->escape($query)]) . '</b>';
        if ($results === []) {
            $text .= "\n\n" . $this->utils->trans('catalog.search_no_results');
        }
        $builder = new InlineKeyboardBuilder();
        foreach (array_chunk($results, 2) as $row) {
            foreach ($row as $entry) {
                $builder->button(
                    $this->utils->escapeButton((string) $entry->getName()),
                    CallbackActions::CATALOG_PREFIX . 'select:store:' . $entry->getId(),
                );
            }
            $builder->row();
        }
        $builder->button($this->utils->trans('common.back'), CallbackActions::CATALOG_PREFIX . 'list:store');
        $this->utils->render($context, $text, $builder->toArray());
    }

    #[\Override]
    public function getListCallback(): string
    {
        return CallbackActions::CATALOG_PREFIX . 'list:store';
    }

}
