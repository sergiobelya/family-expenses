<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\CallbackActions;
use Symfony\Component\Uid\Uuid;

final readonly class ExpenseReportCallbackData
{
    private const array ACTIONS = ['t', 'mo', 'mr', 'd', 'g', 's', 'c', 'r', 'x', 'a', 'm', 'mc', 'me', 'aa', 'b', 'p', 'y', 'pg', 'rd', 'rr', 'cs', 'nr', 're', 'st', 'ex', 'csv', 'xl', 'u', 'cr'];

    public function build(string $action, string $sessionId, int $revision, ?string $value = null): string
    {
        $parts = [CallbackActions::EXPENSE_REPORT_PREFIX . $action, $sessionId, (string) $revision];
        if ($value !== null) {
            $parts[] = $value;
        }

        return implode(':', $parts);
    }

    public function parse(?string $callbackData): ?ExpenseReportCallback
    {
        if ($callbackData === null || strlen($callbackData) > 64 || !str_starts_with($callbackData, CallbackActions::EXPENSE_REPORT_PREFIX)) {
            return null;
        }

        $parts = explode(':', $callbackData);
        if (count($parts) < 4 || count($parts) > 5) {
            return null;
        }
        [$prefix, $action, $sessionId, $revision] = $parts;
        if (
            $prefix !== 'rp'
            || !in_array($action, self::ACTIONS, true)
            || !Uuid::isValid($sessionId)
            || preg_match('/\A\d{1,10}\z/', $revision) !== 1
            || (count($parts) === 5 && preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $parts[4]) !== 1)
        ) {
            return null;
        }

        return new ExpenseReportCallback($action, $sessionId, (int) $revision, $parts[4] ?? null);
    }
}
