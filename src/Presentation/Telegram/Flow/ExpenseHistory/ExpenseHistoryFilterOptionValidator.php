<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Catalog\Application\Query\ListCategoriesQuery;
use App\Catalog\Application\Query\ListStoresQuery;
use App\Catalog\Domain\Entity\Category;
use App\Catalog\Domain\Entity\Store;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use App\Core\Infrastructure\Messenger\MessageBusDispatcherInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use InvalidArgumentException;

final readonly class ExpenseHistoryFilterOptionValidator
{
    public function __construct(private MessageBusDispatcherInterface $messageBusDispatcher) {}

    public function storeIdIfAvailable(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $rawId,
    ): ?StoreId {
        try {
            $id = StoreId::fromString($rawId);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (!$state->hasSelectorOption($id->toRfc4122())) {
            return null;
        }

        /** @var list<Store> $stores */
        $stores = $this->messageBusDispatcher->dispatchQuery(new ListStoresQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));

        foreach ($stores as $store) {
            if ($store->getId()->equals($id)) {
                return $id;
            }
        }

        return null;
    }

    public function categoryIdIfAvailable(
        TelegramFamilyMemberContext $context,
        ExpenseHistoryInteractionState $state,
        string $rawId,
    ): ?CategoryId {
        try {
            $id = CategoryId::fromString($rawId);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (!$state->hasSelectorOption($id->toRfc4122())) {
            return null;
        }

        /** @var list<Category> $categories */
        $categories = $this->messageBusDispatcher->dispatchQuery(new ListCategoriesQuery(
            $context->activeFamily->familyId,
            $context->user->getId(),
        ));

        foreach ($categories as $category) {
            if ($category->getId()->equals($id)) {
                return $id;
            }
        }

        return null;
    }
}
