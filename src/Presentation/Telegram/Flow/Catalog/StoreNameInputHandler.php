<?php

namespace App\Presentation\Telegram\Flow\Catalog;

use App\Catalog\Application\Command\CreateStoreCommand;
use App\Catalog\Application\Command\RenameStoreCommand;
use App\Catalog\Application\Query\FindStoreNameConflictQuery;
use App\Catalog\Application\Query\SearchStoresQuery;
use App\Catalog\Application\Query\StoreNameConflict;
use App\Catalog\Domain\Entity\Store;
use App\Catalog\Domain\Exception\CatalogEntryNotFoundException;
use App\Catalog\Domain\Exception\CatalogNameConflictException;
use App\Catalog\Domain\ValueObject\CatalogName;
use App\Core\Domain\Exception\InvalidValueException;
use App\Core\Domain\ValueObject\StoreId;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Presentation\Telegram\MapExceptionToTranslatableMessage;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class StoreNameInputHandler
{
    public function __construct(
        private CatalogFlowUtils $utils,
        private MapExceptionToTranslatableMessage $exceptionToTranslation,
        private string $listCallback,
        private ?StoreCreationReturnObserverInterface $storeCreationReturnObserver = null,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public function process(
        TelegramFamilyMemberContext $context,
        array $data,
        string $value,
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
        $conflict = $this->findConflictingStore($context, $name, $data);
        if ($conflict !== null) {
            $this->renderHardConflict(
                $context,
                $data,
                $name->getValue(),
                $conflict->name,
                $conflict->storeId->toUuid(),
            );
            return;
        }
        $id = isset($data['id']) ? $this->utils->parseUuid((string) $data['id']) : null;
        $storeId = $id === null ? null : new StoreId($id);
        /** @var Store[] $searchResults */
        $searchResults = $similarityConfirmed ? [] : $this->utils->runQuery(new SearchStoresQuery(
            $familyId,
            $context->user->getId(),
            $name->getValue(),
        ));
        $matches = array_filter(
            $searchResults,
            fn(Store $store): bool => $store->getDedupeKey() !== $name->getDedupeKey()
                && ($storeId === null || !$store->getId()->equals($storeId)),
        );

        $data['value'] = $name->getValue();
        if ($matches !== []) {
            $this->utils->setState($this->utils->newState($context, 'warning', $data));
            $operation = ($data['operation'] ?? 'create') === 'rename' ? 'rename' : 'create';
            $builder = new InlineKeyboardBuilder()
                ->button(
                    $this->utils->trans('catalog.confirm_store_' . $operation),
                    CallbackActions::CATALOG_WARNING_CONFIRM,
                )->row();
            foreach (array_slice($matches, 0, 5) as $match) {
                $builder->button(
                    $this->utils->escapeButton((string) $match->getName()),
                    CallbackActions::CATALOG_WARNING_OPEN_STORE_PREFIX . $match->getId(),
                )->row();
            }
            $builder->button($this->utils->trans('catalog.edit_name'), CallbackActions::CATALOG_WARNING_EDIT)->row()
                ->button($this->utils->trans('common.cancel'), CallbackActions::CATALOG_WARNING_CANCEL);
            $this->utils->render(
                $context,
                $this->utils->trans(
                    'catalog.similar_store_' . $operation,
                    ['%{name}' => $this->utils->escape($name->getValue())],
                ),
                $builder->toArray(),
            );
            return;
        }
        $this->save($context, $data, $renderList, $renderDetails);
    }

    /** @param array<string, mixed> $data */
    private function findConflictingStore(
        TelegramFamilyMemberContext $context,
        CatalogName $name,
        array $data,
    ): ?StoreNameConflict {
        $id = isset($data['id']) ? $this->utils->parseUuid((string) $data['id']) : null;
        $storeId = $id === null ? null : new StoreId($id);

        /** @var StoreNameConflict|null $conflict */
        $conflict = $this->utils->runQuery(new FindStoreNameConflictQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
            $name->getValue(),
            $storeId,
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
        Uuid $existingStoreId,
    ): void {
        $data['value'] = $value;
        $this->utils->setState($this->utils->newState($context, 'hard_conflict', $data));
        $builder = new InlineKeyboardBuilder()
            ->button(
                $this->utils->trans('catalog.open_conflict'),
                CallbackActions::CATALOG_WARNING_OPEN_STORE_PREFIX . $existingStoreId,
            )->row()
            ->button($this->utils->trans('catalog.edit_name'), CallbackActions::CATALOG_WARNING_EDIT)->row()
            ->button($this->utils->trans('common.back'), $this->listCallback);
        $this->utils->render(
            $context,
            $this->utils->trans(
                'catalog.hard_conflict_store',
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
        callable $renderList,
        callable $renderDetails,
    ): void {
        $familyId = $context->activeFamily->familyId;
        $value = (string) ($data['value'] ?? '');
        $id = isset($data['id']) ? $this->utils->parseUuid((string) $data['id']) : null;
        try {
            if (($data['operation'] ?? 'create') === 'rename' && $id !== null) {
                $created = $this->utils->runCommand(new RenameStoreCommand($familyId, new StoreId($id), $context->user->getId(), $value));
            } else {
                $created = $this->utils->runCommand(new CreateStoreCommand($familyId, $context->user->getId(), $value));
            }
        } catch (CatalogNameConflictException $exception) {
            $this->utils->render(
                $context,
                $this->utils->trans(
                    'catalog.hard_conflict_store',
                    ['%{name}' => $this->utils->escape($exception->conflictingName)],
                ),
                $this->utils->backKeyboard($this->listCallback),
            );
            return;
        } catch (CatalogEntryNotFoundException) {
            $renderList($context, 0, 'catalog.unavailable');
            return;
        }

        if (!$created instanceof Store) {
            throw new RuntimeException('Catalog entry was not persisted after a successful command.');
        }
        $returnContext = $data['expense_return_context'] ?? null;
        if (
            ($data['operation'] ?? 'create') !== 'rename'
            && is_array($returnContext)
            && $this->storeCreationReturnObserver !== null
        ) {
            $this->storeCreationReturnObserver->onStoreCreated(
                $context,
                $returnContext,
                $created->getId(),
                $created->getDefaultCategoryId(),
            );
        }
        $renderDetails($context, $created->getId()->toUuid(), 'catalog.saved');
    }
}
