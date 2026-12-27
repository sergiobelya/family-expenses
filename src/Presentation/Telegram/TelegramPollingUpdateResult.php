<?php

namespace App\Presentation\Telegram;

enum TelegramPollingUpdateResult: string
{
    case PROCESSED = 'processed';
    case IN_PROGRESS = 'in_progress';
    case STORAGE_UNAVAILABLE = 'storage_unavailable';
    case FAILED = 'failed';
}
