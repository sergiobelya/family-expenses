<?php

namespace App\Presentation\Telegram\Inbox;

enum TelegramUpdateFailureClass: string
{
    case MALFORMED_UPDATE = 'malformed_update';
    case PROCESSING_ERROR = 'processing_error';

    public function sanitizedError(): string
    {
        return match ($this) {
            self::MALFORMED_UPDATE => 'Telegram update payload is malformed.',
            self::PROCESSING_ERROR => 'Telegram update processing failed.',
        };
    }
}
