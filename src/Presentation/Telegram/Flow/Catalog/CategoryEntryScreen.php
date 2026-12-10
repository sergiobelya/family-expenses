<?php

namespace App\Presentation\Telegram\Flow\Catalog;

use App\Catalog\Application\Command\DeleteCategoryCommand;
use App\Catalog\Application\Query\GetCategoryQuery;
use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Application\Query\SearchCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Exception\CatalogEntryNotFoundException;
use App\Core\Domain\ValueObject\CategoryId;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryCreationReturnContext;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use Symfony\Component\Uid\Uuid;

final class CategoryEntryScreen implements CatalogEntryScreen
{
    private CategoryNameInputHandler $nameInput;

    public function __construct(
        private CatalogFlowUtils $utils,
        private MapExceptionToTranslatableMessage $exceptionToTranslation,
    ) {
        $this->nameInput = new CategoryNameInputHandler(
            $this->utils,
            $this->exceptionToTranslation,
            $this->getListCallback(),
        );
    }

    #[\Override]
    public function renderList(TelegramFamilyMemberContext $context, int $page, ?string $notice = null): void
    {
        $familyId = $context->activeFamily->getId();
        $state = $this->utils->getState($context);
        /** @var Category[] $allEntries */
        $allEntries = $this->utils->runQuery(new ListCategoriesQuery($familyId, $context->user->getId()));
        $total = count($allEntries);
        $start = $page * CatalogFlowUtils::PAGE_SIZE;
        $entries = array_slice($allEntries, $start, CatalogFlowUtils::PAGE_SIZE);

        $text = $this->buildListText($context, $entries, $notice);
        $keyboard = $this->buildListKeyboard($entries, $page, $start, $total);

        $this->utils->setState($this->utils->newState($context, 'list', ['type' => 'category', 'page' => $page]));
        $this->utils->render($context, $text, $keyboard, $state);
    }

    /**
     * @param Category[] $entries
     */
    private function buildListText(TelegramFamilyMemberContext $context, array $entries, ?string $notice): string
    {
        $text = '<b>' . $this->utils->trans('catalog.categories_title') . '</b> · 👪 <b>'
            . $this->utils->escape((string) $context->activeFamily->getName()) . '</b>';
        if ($notice !== null) {
            $text .= "\n\n" . $this->utils->trans($notice);
        }
        if ($entries === []) {
            $text .= "\n\n" . $this->utils->trans('catalog.categories_empty');
        } else {
            foreach ($entries as $entry) {
                $text .= "\n• " . $this->utils->escape((string) $entry->getName());
            }
        }
        return $text;
    }

    /**
     * @param Category[] $entries
     * @return array<string, mixed>
     */
    private function buildListKeyboard(array $entries, int $page, int $start, int $total): array
    {
        $builder = new InlineKeyboardBuilder();
        $builder->button(
            $this->utils->trans('catalog.add'),
            CallbackActions::CATALOG_PREFIX . 'add:category',
        )->button($this->utils->trans('catalog.search'), CallbackActions::CATALOG_SEARCH_PREFIX . 'category')->row();
        foreach (array_chunk($entries, 2) as $row) {
            foreach ($row as $entry) {
                $builder->button(
                    $this->utils->escapeButton((string) $entry->getName()),
                    CallbackActions::CATALOG_PREFIX . 'select:category:' . $entry->getId(),
                );
            }
            $builder->row();
        }
        if ($page > 0) {
            $builder->button($this->utils->trans('selector.previous'), sprintf('%scategory:%d', CallbackActions::CATALOG_PAGE_PREFIX, $page - 1));
        }
        if ($start + CatalogFlowUtils::PAGE_SIZE < $total) {
            $builder->button($this->utils->trans('selector.next'), sprintf('%scategory:%d', CallbackActions::CATALOG_PAGE_PREFIX, $page + 1));
        }
        if ($page > 0 || $start + CatalogFlowUtils::PAGE_SIZE < $total) {
            $builder->row();
        }
        return $builder->toArray();
    }

    #[\Override]
    public function renderDetails(TelegramFamilyMemberContext $context, Uuid $id, ?string $notice = null): void
    {
        $entry = $this->getCategory($context, new CategoryId($id));
        if ($entry === null) {
            $this->renderList($context, 0, 'catalog.unavailable');
            return;
        }
        $text = '<b>' . $this->utils->escape((string) $entry->getName()) . '</b>';
        $builder = new InlineKeyboardBuilder()
            ->button($this->utils->trans('catalog.rename'), CallbackActions::CATALOG_RENAME_PREFIX . 'category:' . $id)->row()
            ->button($this->utils->trans('catalog.delete'), CallbackActions::CATALOG_PREFIX . 'confirm:category:' . $id)->row()
            ->button($this->utils->trans('common.back'), CallbackActions::CATALOG_PREFIX . 'list:category');
        $this->utils->setState($this->utils->newState($context, 'category_details', ['category_id' => (string) $id]));
        if ($notice !== null) {
            $text .= "\n\n" . $this->utils->trans($notice);
        }
        $this->utils->render($context, $text, $builder->toArray());
    }

    #[\Override]
    public function renderDeleteConfirmation(TelegramFamilyMemberContext $context, Uuid $id): void
    {
        $entry = $this->getCategory($context, new CategoryId($id));
        if ($entry === null) {
            $this->renderList($context, 0, 'catalog.unavailable');
            return;
        }
        $this->utils->setState($this->utils->newState($context, 'delete_confirmation', [
            'type' => 'category',
            'id' => (string) $id,
        ]));
        $builder = new InlineKeyboardBuilder()
            ->button($this->utils->trans('catalog.confirm_delete'), CallbackActions::CATALOG_DELETE_PREFIX . 'category:' . $id)->row()
            ->button($this->utils->trans('catalog.keep'), CallbackActions::CATALOG_PREFIX . 'select:category:' . $id);
        $this->utils->render(
            $context,
            $this->utils->trans('catalog.delete_confirmation', ['%{name}' => $this->utils->escape((string) $entry->getName())]),
            $builder->toArray(),
        );
    }

    #[\Override]
    public function deleteEntry(TelegramFamilyMemberContext $context, Uuid $id): void
    {
        $familyId = $context->activeFamily->getId();
        try {
            $this->utils->runCommand(new DeleteCategoryCommand($familyId, new CategoryId($id), $context->user->getId()));
        } catch (CatalogEntryNotFoundException) {
            $this->renderList($context, 0, 'catalog.unavailable');
            return;
        }
        $this->renderList($context, 0, 'catalog.category_deleted');
    }

    #[\Override]
    public function startNameInput(
        TelegramFamilyMemberContext $context,
        string $operation,
        ?Uuid $id = null,
        ?string $returnStoreId = null,
        ?string $prefill = null,
        ?array $expenseReturnContext = null,
    ): void {
        $returnContext = $expenseReturnContext === null
            ? null
            : ExpenseCategoryCreationReturnContext::fromArray($expenseReturnContext);
        if ($expenseReturnContext !== null && $returnContext === null) {
            $this->renderList($context, 0, 'catalog.unavailable');
            return;
        }
        $this->showNameInput($context, $operation, $id, $returnStoreId, $prefill, $returnContext);
    }

    public function startExpenseReturnNameInput(
        TelegramFamilyMemberContext $context,
        ?string $prefill,
        ExpenseCategoryCreationReturnContext $returnContext,
    ): void {
        $this->showNameInput($context, 'create', null, null, $prefill, $returnContext);
    }

    private function showNameInput(
        TelegramFamilyMemberContext $context,
        string $operation,
        ?Uuid $id,
        ?string $returnStoreId,
        ?string $prefill,
        ?ExpenseCategoryCreationReturnContext $expenseReturnContext,
    ): void {
        $value = $prefill ?? '';
        if ($id !== null) {
            $entry = $this->getCategory($context, new CategoryId($id));
            if ($entry === null) {
                $this->renderList($context, 0, 'catalog.unavailable');
                return;
            }
            $value = (string) $entry->getName();
        }
        $data = [
            'type' => 'category',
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
            $data['expense_return_context'] = $expenseReturnContext->toArray();
        }
        $this->utils->setState($this->utils->newState($context, 'category_name', $data));
        $prompt = $this->utils->namePrompt($value);
        if ($expenseReturnContext !== null) {
            $prompt = $expenseReturnContext->pauseMessage . "\n\n" . $prompt;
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
        $returnStoreId = isset($data['return_store_id']) ? (string) $data['return_store_id'] : null;
        $this->nameInput->process(
            $context,
            $data,
            $value,
            $returnStoreId,
            fn(TelegramFamilyMemberContext $ctx, int $page, ?string $notice) => $this->renderList($ctx, $page, $notice),
            fn(TelegramFamilyMemberContext $ctx, Uuid $id, ?string $notice) => $this->renderDetails($ctx, $id, $notice),
            $similarityConfirmed,
        );
    }

    #[\Override]
    public function startSearch(TelegramFamilyMemberContext $context): void
    {
        $this->utils->setState($this->utils->newState($context, 'search', [
            'type' => 'category',
        ]));
        $this->utils->render(
            $context,
            $this->utils->trans('catalog.search_prompt'),
            $this->utils->formKeyboard(CallbackActions::CATALOG_PREFIX . 'list:category'),
        );
    }

    #[\Override]
    public function searchAndRender(TelegramFamilyMemberContext $context, string $query): void
    {
        /** @var Category[] $results */
        $results = $this->utils->runQuery(new SearchCategoriesQuery(
            $context->activeFamily->getId(),
            $context->user->getId(),
            $query,
        ));
        $this->renderSearchResults($context, $query, $results);
    }

    private function getCategory(TelegramFamilyMemberContext $context, CategoryId $categoryId): ?Category
    {
        /** @var Category|null $category */
        $category = $this->utils->runQuery(new GetCategoryQuery(
            $context->activeFamily->getId(),
            $context->user->getId(),
            $categoryId,
        ));

        return $category;
    }

    /**
     * @param Category[] $results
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
                    CallbackActions::CATALOG_PREFIX . 'select:category:' . $entry->getId(),
                );
            }
            $builder->row();
        }
        $builder->button($this->utils->trans('common.back'), CallbackActions::CATALOG_PREFIX . 'list:category');
        $this->utils->render($context, $text, $builder->toArray());
    }

    #[\Override]
    public function getListCallback(): string
    {
        return CallbackActions::CATALOG_PREFIX . 'list:category';
    }

}
