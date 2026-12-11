<?php

namespace App\Presentation\Telegram\Flow\Catalog;

use App\Catalog\Application\Command\CreateCategoryCommand;
use App\Catalog\Application\Command\RenameCategoryCommand;
use App\Catalog\Application\Query\CategoryNameConflict;
use App\Catalog\Application\Query\FindCategoryNameConflictQuery;
use App\Catalog\Application\Query\SearchCategoriesQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Exception\CatalogEntryNotFoundException;
use App\Catalog\Domain\Exception\CatalogNameConflictException;
use App\Catalog\Domain\ValueObject\CatalogName;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\CategoryId;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Flow\Expense\ExpenseCategoryCreationReturnContext;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class CategoryNameInputHandler
{
    public function __construct(
        private CatalogFlowUtils $utils,
        private MapExceptionToTranslatableMessage $exceptionToTranslation,
        private string $listCallback,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public function process(
        TelegramFamilyMemberContext $context,
        array $data,
        string $value,
        ?string $returnStoreId,
        callable $renderList,
        callable $renderDetails,
        bool $similarityConfirmed = false,
    ): void {
        try {
            $name = CatalogName::fromString($value);
        } catch (InvalidValueException $e) {
            $this->utils->render(
                $context,
                $this->utils->translateMessage(($this->exceptionToTranslation)($e), $context->language),
                $this->utils->backKeyboard($this->listCallback),
            );
            return;
        }

        $familyId = $context->activeFamily->familyId;
        $conflict = $this->findConflictingCategory($context, $name, $data);
        if ($conflict !== null) {
            $this->renderHardConflict(
                $context,
                $data,
                $name->getValue(),
                $conflict->name,
                $conflict->categoryId->toUuid(),
            );
            return;
        }
        $id = isset($data['id']) ? $this->utils->parseUuid((string) $data['id']) : null;
        $categoryId = $id === null ? null : new CategoryId($id);
        /** @var Category[] $searchResults */
        $searchResults = $similarityConfirmed ? [] : $this->utils->runQuery(new SearchCategoriesQuery(
            $familyId,
            $context->user->getId(),
            $name->getValue(),
        ));
        $matches = array_filter(
            $searchResults,
            fn(Category $category): bool => $category->getDedupeKey() !== $name->getDedupeKey()
                && ($categoryId === null || !$category->getId()->equals($categoryId)),
        );

        $data['value'] = $name->getValue();
        if ($matches !== []) {
            $this->utils->setState($this->utils->newState($context, 'warning', $data));
            $operation = ($data['operation'] ?? 'create') === 'rename' ? 'rename' : 'create';
            $builder = new InlineKeyboardBuilder()
                ->button(
                    $this->utils->trans('catalog.confirm_category_' . $operation),
                    CallbackActions::CATALOG_WARNING_CONFIRM,
                )->row();
            foreach (array_slice($matches, 0, 5) as $match) {
                $builder->button(
                    $this->utils->escapeButton((string) $match->getName()),
                    CallbackActions::CATALOG_WARNING_OPEN_CATEGORY_PREFIX . $match->getId(),
                )->row();
            }
            $builder->button($this->utils->trans('catalog.edit_name'), CallbackActions::CATALOG_WARNING_EDIT)->row()
                ->button($this->utils->trans('common.cancel'), CallbackActions::CATALOG_WARNING_CANCEL);
            $this->utils->render(
                $context,
                $this->utils->trans(
                    'catalog.similar_category_' . $operation,
                    ['%{name}' => $this->utils->escape($name->getValue())],
                ),
                $builder->toArray(),
            );
            return;
        }
        $this->save($context, $data, $returnStoreId, $renderList, $renderDetails);
    }

    /** @param array<string, mixed> $data */
    private function findConflictingCategory(
        TelegramFamilyMemberContext $context,
        CatalogName $name,
        array $data,
    ): ?CategoryNameConflict {
        $id = isset($data['id']) ? $this->utils->parseUuid((string) $data['id']) : null;
        $categoryId = $id === null ? null : new CategoryId($id);

        /** @var CategoryNameConflict|null $conflict */
        $conflict = $this->utils->runQuery(new FindCategoryNameConflictQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $name->getValue(),
            $categoryId,
        ));

        return $conflict;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderHardConflict(
        TelegramFamilyMemberContext $context,
        array $data,
        string $value,
        string $existingName,
        Uuid $existingId,
    ): void {
        $data['value'] = $value;
        $this->utils->setState($this->utils->newState($context, 'hard_conflict', $data));
        $builder = new InlineKeyboardBuilder()
            ->button(
                $this->utils->trans('catalog.open_conflict'),
                CallbackActions::CATALOG_WARNING_OPEN_CATEGORY_PREFIX . $existingId,
            )->row()
            ->button($this->utils->trans('catalog.edit_name'), CallbackActions::CATALOG_WARNING_EDIT)->row()
            ->button($this->utils->trans('common.back'), $this->listCallback);
        $this->utils->render(
            $context,
            $this->utils->trans(
                'catalog.hard_conflict_category',
                ['%{name}' => $this->utils->escape($existingName)],
            ),
            $builder->toArray(),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function save(
        TelegramFamilyMemberContext $context,
        array $data,
        ?string $returnStoreId,
        callable $renderList,
        callable $renderDetails,
    ): void {
        $familyId = $context->activeFamily->familyId;
        $value = (string) ($data['value'] ?? '');
        $id = isset($data['id']) ? $this->utils->parseUuid((string) $data['id']) : null;
        try {
            if (($data['operation'] ?? 'create') === 'rename' && $id !== null) {
                $created = $this->utils->runCommand(new RenameCategoryCommand($familyId, new CategoryId($id), $context->user->getId(), $value));
            } else {
                $created = $this->utils->runCommand(new CreateCategoryCommand($familyId, $context->user->getId(), $value));
            }
        } catch (CatalogNameConflictException $exception) {
            $this->utils->render(
                $context,
                $this->utils->trans(
                    'catalog.hard_conflict_category',
                    ['%{name}' => $this->utils->escape($exception->conflictingName)],
                ),
                $this->utils->backKeyboard($this->listCallback),
            );
            return;
        } catch (CatalogEntryNotFoundException) {
            $renderList($context, 0, 'catalog.unavailable');
            return;
        }

        if (!$created instanceof Category) {
            throw new RuntimeException('Catalog entry was not persisted after a successful command.');
        }

        $expenseReturnContext = $data['expense_return_context'] ?? null;
        if (is_array($expenseReturnContext)) {
            $returnContext = ExpenseCategoryCreationReturnContext::fromArray($expenseReturnContext);
            if ($returnContext !== null) {
                $this->showCreatedCategoryForExpenseReturn($context, $created, $returnContext);
                return;
            }
        }

        if ($returnStoreId !== null) {
            $this->utils->setState($this->utils->newState($context, 'created_category_return', [
                'store_id' => $returnStoreId,
                'category_id' => (string) $created->getId(),
            ]));
            $builder = new InlineKeyboardBuilder()
                ->button($this->utils->trans('catalog.set_as_default'), CallbackActions::CATALOG_RETURN_PREFIX . $created->getId())->row()
                ->button($this->utils->trans('common.back'), CallbackActions::CATALOG_DEFAULT_CATEGORY_OPEN_PREFIX . $returnStoreId);
            $this->utils->render($context, $this->utils->trans('catalog.category_created'), $builder->toArray());
            return;
        }

        $renderDetails($context, $created->getId()->toUuid(), 'catalog.saved');
    }

    private function showCreatedCategoryForExpenseReturn(
        TelegramFamilyMemberContext $context,
        Category $category,
        ExpenseCategoryCreationReturnContext $returnContext,
    ): void {
        $this->utils->setState($this->utils->newState($context, 'created_expense_category_return', [
            'category_id' => (string) $category->getId(),
            'expense_return_context' => $returnContext->toArray(),
        ]));
        $builder = new InlineKeyboardBuilder()->button(
            $this->utils->trans('expense.add.draft.return'),
            CallbackActions::CATALOG_RETURN_CATEGORY_PREFIX
                . rtrim(strtr(base64_encode($category->getId()->toUuid()->toBinary()), '+/', '-_'), '='),
        );
        $this->utils->render(
            $context,
            $this->utils->trans('catalog.category_created'),
            $builder->toArray(),
        );
    }
}
