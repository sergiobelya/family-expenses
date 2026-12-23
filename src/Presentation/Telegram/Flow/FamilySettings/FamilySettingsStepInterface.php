<?php

namespace App\Presentation\Telegram\Flow\FamilySettings;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

interface FamilySettingsStepInterface
{
    public function handle(
        TelegramUpdate $update,
        TelegramFamilyMemberContext $context,
        UserInteractionState $state,
    ): ?UserInteractionState;
}
