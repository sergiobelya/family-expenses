<?php

namespace App\Presentation\Telegram\Inbox;

enum TelegramUpdateInboxClaimStatus
{
    case CLAIMED;
    case IN_PROGRESS;
    case PROCESSED;
    case QUARANTINED;
}
