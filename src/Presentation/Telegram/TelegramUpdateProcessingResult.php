<?php

namespace App\Presentation\Telegram;

enum TelegramUpdateProcessingResult
{
    case PROCESSED;
    case DUPLICATE;
    case IN_PROGRESS;
    case RETRYABLE_FAILURE;
    case QUARANTINED;
}
