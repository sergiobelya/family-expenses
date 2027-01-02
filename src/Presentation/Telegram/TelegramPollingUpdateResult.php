<?php

namespace App\Presentation\Telegram;

enum TelegramPollingUpdateResult: string
{
    case PROCESSED = 'processed';
    case IN_PROGRESS = 'in_progress';
    case STORAGE_UNAVAILABLE = 'storage_unavailable';
    case RETRYABLE_FAILURE = 'retryable_failure';
    case NO_PROGRESS = 'no_progress';
    case FAILED = 'failed';
}
