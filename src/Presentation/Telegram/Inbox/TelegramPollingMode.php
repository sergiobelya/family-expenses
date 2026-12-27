<?php

namespace App\Presentation\Telegram\Inbox;

enum TelegramPollingMode: string
{
    case NORMAL = 'normal';
    case RECOVERING = 'recovering';
}
