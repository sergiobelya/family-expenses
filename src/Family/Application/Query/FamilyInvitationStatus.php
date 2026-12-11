<?php

namespace App\Family\Application\Query;

enum FamilyInvitationStatus: string
{
    case ACTIVE = 'active';
    case REVOKED = 'revoked';
    case EXPIRED = 'expired';
    case FULLY_USED = 'fully_used';
}
