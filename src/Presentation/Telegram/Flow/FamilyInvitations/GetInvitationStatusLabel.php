<?php

declare(strict_types=1);

namespace App\Presentation\Telegram\Flow\FamilyInvitations;

use App\Family\Application\Query\FamilyInvitationStatus;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class GetInvitationStatusLabel
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {}

    public function __invoke(FamilyInvitationStatus $status): string
    {
        return $this->translator->trans(match ($status) {
            FamilyInvitationStatus::ACTIVE => 'family.invite.status_active',
            FamilyInvitationStatus::REVOKED => 'family.invite.status_revoked',
            FamilyInvitationStatus::EXPIRED => 'family.invite.status_expired',
            FamilyInvitationStatus::FULLY_USED => 'family.invite.status_fully_used',
        });
    }
}
