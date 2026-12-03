<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

interface UserContextFlowHandlerInterface extends FlowHandlerInterface
{
    public function handle(
        TelegramUpdate $update,
        TelegramUserContext $context,
        ?UserInteractionState $state = null,
    ): void;
}
