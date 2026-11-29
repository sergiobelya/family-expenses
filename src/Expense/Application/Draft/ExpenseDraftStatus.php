<?php

namespace App\Expense\Application\Draft;

/**
 * Lifecycle states for an expense draft workflow.
 */
enum ExpenseDraftStatus: string
{
    case ACTIVE = 'active';
    case PAUSED = 'paused';
    case SAVING = 'saving';
    case SAVE_UNKNOWN = 'save_unknown';
    case SAVED = 'saved';
    case DISCARDED = 'discarded';

    /**
     * Whether this state cannot be resumed.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::SAVED, self::DISCARDED => true,
            default => false,
        };
    }

    /**
     * Whether this state is stored as a short-lived Redis draft.
     */
    public function isTemporary(): bool
    {
        return match ($this) {
            self::ACTIVE, self::PAUSED => true,
            default => false,
        };
    }

    /**
     * Whether this state requires durable storage for recovery.
     */
    public function isDurable(): bool
    {
        return match ($this) {
            self::SAVING, self::SAVE_UNKNOWN => true,
            default => false,
        };
    }
}
