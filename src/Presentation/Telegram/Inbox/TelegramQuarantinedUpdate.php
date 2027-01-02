<?php

namespace App\Presentation\Telegram\Inbox;

use DateTimeImmutable;

final readonly class TelegramQuarantinedUpdate
{
    public function __construct(
        public int $updateId,
        public int $attemptCount,
        public ?TelegramUpdateFailureClass $failureClass,
        public ?string $sanitizedError,
        public ?DateTimeImmutable $firstFailureAt,
        public ?DateTimeImmutable $lastFailureAt,
        public DateTimeImmutable $quarantinedAt,
    ) {}
}
