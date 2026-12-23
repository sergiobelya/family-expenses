<?php

namespace App\Presentation\Telegram\Flow\FamilyCreation;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Context\TelegramUserContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

interface FamilyCreationStepInterface
{
    public function handle(
        TelegramUpdate $update,
        TelegramUserContext $context,
        UserInteractionState $state,
    ): ?UserInteractionState;
}
