<?php

namespace App\Presentation\Telegram\Inbox;

final readonly class TelegramUpdateInboxClaimResult
{
    private function __construct(
        public TelegramUpdateInboxClaimStatus $status,
        public ?TelegramUpdateInboxClaim $claim,
    ) {}

    public static function claimed(TelegramUpdateInboxClaim $claim): self
    {
        return new self(TelegramUpdateInboxClaimStatus::CLAIMED, $claim);
    }

    public static function inProgress(): self
    {
        return new self(TelegramUpdateInboxClaimStatus::IN_PROGRESS, null);
    }

    public static function processed(): self
    {
        return new self(TelegramUpdateInboxClaimStatus::PROCESSED, null);
    }

    public static function quarantined(): self
    {
        return new self(TelegramUpdateInboxClaimStatus::QUARANTINED, null);
    }
}
