<?php

namespace App\Presentation\Telegram\Flow;

use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\DTO\TelegramUpdate;

interface InterceptingFamilyContextFlowHandlerInterface extends FamilyContextFlowHandlerInterface
{
    public function tryHandle(TelegramUpdate $update, TelegramFamilyMemberContext $context): bool;
}
