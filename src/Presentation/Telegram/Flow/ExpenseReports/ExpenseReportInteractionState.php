<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Core\Infrastructure\Persistence\Redis\UserInteractionState;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;

final readonly class ExpenseReportInteractionState
{
    public const string FLOW = 'expense_report';
    public const string SETTINGS = 'settings';
    public const string RATE_CHOICES = 'rate_choices';
    public const string MONTH_PICKER = 'month_picker';
    public const string MONTH_RANGE_START = 'month_range_start';
    public const string MONTH_RANGE_END = 'month_range_end';
    public const string AWAIT_MONTH = 'await_month';
    public const string AWAIT_MONTH_RANGE = 'await_month_range';
    public const string AWAIT_EXACT_DATES = 'await_exact_dates';
    public const string AWAIT_MANUAL_RATE = 'await_manual_rate';
    public const string CONFIRM_MANUAL_RATE = 'confirm_manual_rate';
    public const string PROCESSING = 'processing';

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(
        public string $step,
        public array $data,
    ) {}

    public static function fromUserState(?UserInteractionState $state): ?self
    {
        if ($state === null || $state->flow !== self::FLOW) {
            return null;
        }

        return new self($state->step, $state->data);
    }

    public function acceptsText(TelegramFamilyMemberContext $context): bool
    {
        return in_array($this->step, [
            self::AWAIT_MONTH,
            self::AWAIT_MONTH_RANGE,
            self::AWAIT_EXACT_DATES,
            self::AWAIT_MANUAL_RATE,
        ], true)
            && ($this->data['chat_id'] ?? null) === $context->chatId;
    }

    public function sessionId(): ?string
    {
        $sessionId = $this->data['session_id'] ?? null;

        return is_string($sessionId) ? $sessionId : null;
    }

    public function messageId(): ?int
    {
        $messageId = $this->data['message_id'] ?? null;

        return is_int($messageId) && $messageId > 0 ? $messageId : null;
    }

    public function sourceCurrency(): ?string
    {
        $currency = $this->data['source_currency'] ?? null;

        return is_string($currency) ? $currency : null;
    }

    public function manualRate(): ?string
    {
        $rate = $this->data['manual_rate'] ?? null;

        return is_string($rate) ? $rate : null;
    }
}
