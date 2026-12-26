<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\Interaction\UserInteractionState;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Reporting\Application\Export\ExpenseReportExportFormat;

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
    public const string RESULT = 'result';
    public const string RATE_DETAILS = 'rate_details';
    public const string OUTCOME_ERROR = 'outcome_error';
    public const string EXPORT_CHOICES = 'export_choices';
    public const string EXPORT_PROCESSING = 'export_processing';
    public const string EXPORT_ERROR = 'export_error';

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
        $sessionId = $this->data['report_id'] ?? $this->data['session_id'] ?? null;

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

    public function page(): int
    {
        $page = $this->data['page'] ?? null;

        return is_int($page) && $page >= 0 ? $page : 0;
    }

    public function returnPage(): int
    {
        $page = $this->data['return_page'] ?? null;

        return is_int($page) && $page >= 0 ? $page : 0;
    }

    public function messageKey(): ?string
    {
        $messageKey = $this->data['message_key'] ?? null;

        return is_string($messageKey) ? $messageKey : null;
    }

    public function hasRateChoices(): bool
    {
        return ($this->data['has_rate_choices'] ?? null) === true;
    }

    public function exportRequestId(): ?string
    {
        $requestId = $this->data['export_request_id'] ?? null;

        return is_string($requestId) && preg_match('/\A[a-f0-9]{32}\z/', $requestId) === 1
            ? $requestId
            : null;
    }

    public function exportFormat(): ?ExpenseReportExportFormat
    {
        $format = $this->data['export_format'] ?? ExpenseReportExportFormat::CSV->value;

        return is_string($format) ? ExpenseReportExportFormat::tryFrom($format) : null;
    }

    public function isExportDeliveryFailure(): bool
    {
        return ($this->data['export_delivery_failed'] ?? false) === true;
    }

    /** @return list<string> */
    public function unavailableCurrencies(): array
    {
        $currencies = $this->data['unavailable_currencies'] ?? null;
        if (!is_array($currencies) || !array_is_list($currencies)) {
            return [];
        }

        return array_values(array_filter($currencies, is_string(...)));
    }
}
