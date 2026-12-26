<?php

namespace App\Presentation\Telegram\Flow\Catalog;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

interface StoreCreationReturnObserverInterface
{
    /**
     * @param array<string, mixed> $returnContext
     */
    public function onStoreCreated(
        TelegramFamilyMemberContext $context,
        array $returnContext,
        StoreId $storeId,
        ?CategoryId $defaultCategoryId,
    ): void;
}
