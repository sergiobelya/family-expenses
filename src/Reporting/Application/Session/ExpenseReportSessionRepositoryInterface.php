<?php

namespace App\Reporting\Application\Session;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;

interface ExpenseReportSessionRepositoryInterface
{
    public function create(ExpenseReportSession $session): void;

    public function find(string $sessionId, FamilyId $familyId, UserId $userId, int $privateChatId): ?ExpenseReportSession;

    public function save(
        ExpenseReportSession $session,
        int $expectedRevision,
        ?string $expectedGenerationKey,
    ): bool;
}
