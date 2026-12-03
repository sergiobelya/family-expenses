<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

interface FamilyContextFlowHandlerInterface extends FlowHandlerInterface
{
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        ?UserInteractionState $state = null,
    ): void;
}
