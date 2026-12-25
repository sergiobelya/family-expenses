<?php

namespace App\Presentation\Telegram\Client;

use Monolog\LogRecord;

final readonly class TelegramBotTokenRedactionProcessor
{
    public function __construct(private TelegramBotTokenRedactor $tokenRedactor) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->tokenRedactor->redact($record->message),
            context: $this->tokenRedactor->redactArray($record->context),
            extra: $this->tokenRedactor->redactArray($record->extra),
        );
    }
}
