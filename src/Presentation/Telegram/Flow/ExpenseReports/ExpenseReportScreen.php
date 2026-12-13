<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Context\TelegramFamilyMemberContext;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Reporting\Application\Projection\ExpenseReportRateRequirement;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
use App\Reporting\Application\Session\ExpenseReportRateChoice;
use App\Reporting\Application\Session\ExpenseReportRateChoiceType;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use LogicException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseReportScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private ExpenseReportCallbackData $callbackData,
    ) {}

    public function showSettings(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportRateRequirements $requirements,
        ?int $messageId,
        bool $currentMonthSelected = false,
    ): int {
        $text = $this->trans('expense.report.settings_title', $context, [
            '%{family_name}' => htmlspecialchars($context->activeFamily->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '%{currency}' => (string) $session->reportingCurrency,
            '%{period_start}' => $session->periodStart->format('Y-m-d'),
            '%{period_end}' => $session->periodEnd->format('Y-m-d'),
            '%{grouping}' => $this->groupingLabel($session->timeGrouping, $context),
            '%{store_grouping}' => $this->trans(
                $session->groupByStore ? 'expense.report.enabled' : 'expense.report.disabled',
                $context,
            ),
            '%{category_grouping}' => $this->trans(
                $session->groupByCategory ? 'expense.report.enabled' : 'expense.report.disabled',
                $context,
            ),
        ]);
        $keyboard = new InlineKeyboardBuilder();
        $this->addButton(
            $keyboard,
            $context,
            $session,
            $currentMonthSelected ? 'expense.report.this_month_selected' : 'expense.report.this_month',
            't',
        );
        $this->addButton($keyboard, $context, $session, 'expense.report.month', 'mo');
        $keyboard->row();
        $this->addButton($keyboard, $context, $session, 'expense.report.month_range', 'mr');
        $this->addButton($keyboard, $context, $session, 'expense.report.exact_dates', 'd');
        $keyboard->row();

        foreach (ReportTimeGrouping::cases() as $grouping) {
            $label = $this->trans(
                $session->timeGrouping === $grouping ? 'expense.report.grouping_selected' : $this->groupingKey($grouping),
                $context,
                $session->timeGrouping === $grouping ? ['%{grouping}' => $this->groupingLabel($grouping, $context)] : [],
            );
            $this->addButton($keyboard, $context, $session, $label, 'g', $grouping->value);
            $keyboard->row();
        }

        $this->addButton($keyboard, $context, $session, $this->trans('expense.report.toggle_store', $context, [
            '%{state}' => $this->trans($session->groupByStore ? 'expense.report.enabled' : 'expense.report.disabled', $context),
        ]), 's');
        $this->addButton($keyboard, $context, $session, $this->trans('expense.report.toggle_category', $context, [
            '%{state}' => $this->trans($session->groupByCategory ? 'expense.report.enabled' : 'expense.report.disabled', $context),
        ]), 'c');
        $keyboard->row();

        if ($requirements->expenseCount === 0) {
            $text .= "\n\n" . $this->trans('expense.report.no_expenses', $context);
        } elseif ($requirements->requirements !== []) {
            $this->addButton($keyboard, $context, $session, 'expense.report.review_rates', 'r');
            $keyboard->row();
        } else {
            $this->addButton($keyboard, $context, $session, 'expense.report.generate', 'x');
            $keyboard->row();
        }
        $keyboard->button($this->trans('common.main_menu', $context), CallbackActions::NAV_MAIN_MENU);

        return $this->display($context, $messageId, $text, $keyboard->toArray());
    }

    public function showRateChoices(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportRateRequirements $requirements,
        ?int $messageId,
    ): int {
        $text = $this->trans('expense.report.rate_choices_title', $context, [
            '%{currency}' => (string) $session->reportingCurrency,
        ]);
        $keyboard = new InlineKeyboardBuilder();
        foreach ($requirements->requirements as $requirement) {
            $choice = $session->choiceFor($requirement->sourceCurrency);
            $text .= "\n\n" . $this->pairSummary($requirement, $session, $choice, $context);
            $this->addButton(
                $keyboard,
                $context,
                $session,
                $this->trans('expense.report.automatic', $context),
                'a',
                (string) $requirement->sourceCurrency,
            );
            $this->addButton(
                $keyboard,
                $context,
                $session,
                $this->trans('expense.report.manual', $context),
                'm',
                (string) $requirement->sourceCurrency,
            );
            $keyboard->row();
        }
        $this->addButton($keyboard, $context, $session, 'expense.report.automatic_all', 'aa');
        $keyboard->row();
        $this->addButton($keyboard, $context, $session, 'expense.report.generate', 'x');
        $keyboard->row();
        $this->addButton($keyboard, $context, $session, 'expense.report.back_to_settings', 'b');
        $keyboard->button($this->trans('common.main_menu', $context), CallbackActions::NAV_MAIN_MENU);

        return $this->display($context, $messageId, $text, $keyboard->toArray());
    }

    public function showPeriodPrompt(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ?int $messageId,
        string $promptKey,
        ?string $error = null,
    ): int {
        $text = $this->trans($promptKey, $context);
        if ($error !== null) {
            $text .= "\n\n" . $this->trans($error, $context);
        }
        $keyboard = new InlineKeyboardBuilder();
        $this->addButton($keyboard, $context, $session, 'expense.report.back_to_settings', 'b');
        $keyboard->button($this->trans('common.main_menu', $context), CallbackActions::NAV_MAIN_MENU);

        return $this->display($context, $messageId, $text, $keyboard->toArray());
    }

    public function showMonthPicker(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        int $year,
        string $step,
        ?string $rangeStart,
        ?int $messageId,
        ?string $error = null,
    ): int {
        $text = $this->trans(match ($step) {
            ExpenseReportInteractionState::MONTH_PICKER => 'expense.report.choose_month',
            ExpenseReportInteractionState::MONTH_RANGE_START => 'expense.report.choose_start_month',
            default => 'expense.report.choose_end_month',
        }, $context, [
            '%{year}' => (string) $year,
            '%{start_month}' => $rangeStart ?? '',
        ]);
        if ($error !== null) {
            $text .= "\n\n" . $this->trans($error, $context);
        }
        $keyboard = new InlineKeyboardBuilder();
        for ($month = 1; $month <= 12; ++$month) {
            $keyboard->button(
                $this->monthName($month, $year, $context),
                $this->callbackData->build('p', $session->id, $session->revision, sprintf('%04d-%02d', $year, $month)),
            );
            if ($month % 3 === 0) {
                $keyboard->row();
            }
        }
        $keyboard->button('‹', $this->callbackData->build('y', $session->id, $session->revision, sprintf('%04d', max(1, $year - 1))));
        $keyboard->button('›', $this->callbackData->build('y', $session->id, $session->revision, sprintf('%04d', min(9999, $year + 1))));
        $keyboard->row();
        $this->addButton($keyboard, $context, $session, 'expense.report.back_to_settings', 'b');
        $keyboard->button($this->trans('common.main_menu', $context), CallbackActions::NAV_MAIN_MENU);

        return $this->display($context, $messageId, $text, $keyboard->toArray());
    }

    public function showManualRatePrompt(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportRateRequirement $requirement,
        ?int $messageId,
        ?string $error = null,
    ): int {
        $text = $this->trans('expense.report.manual_prompt', $context, [
            '%{source}' => (string) $requirement->sourceCurrency,
            '%{target}' => (string) $session->reportingCurrency,
            '%{count}' => (string) $requirement->expenseCount,
        ]);
        if ($error !== null) {
            $text .= "\n\n" . $this->trans($error, $context);
        }
        $keyboard = new InlineKeyboardBuilder();
        $this->addButton($keyboard, $context, $session, 'expense.report.back_to_choices', 'b');
        $keyboard->button($this->trans('expense.report.cancel', $context), CallbackActions::NAV_MAIN_MENU);

        return $this->display($context, $messageId, $text, $keyboard->toArray());
    }

    public function showManualRateConfirmation(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportRateRequirement $requirement,
        string $rate,
        ?int $messageId,
    ): int {
        $text = $this->trans('expense.report.manual_confirm', $context, [
            '%{source}' => (string) $requirement->sourceCurrency,
            '%{target}' => (string) $session->reportingCurrency,
            '%{rate}' => $rate,
            '%{count}' => (string) $requirement->expenseCount,
        ]);
        $keyboard = new InlineKeyboardBuilder();
        $this->addButton($keyboard, $context, $session, 'expense.report.use_rate', 'mc', (string) $requirement->sourceCurrency);
        $this->addButton($keyboard, $context, $session, 'expense.report.edit_rate', 'me', (string) $requirement->sourceCurrency);
        $keyboard->row();
        $this->addButton($keyboard, $context, $session, 'expense.report.back_to_choices', 'b');
        $keyboard->button($this->trans('expense.report.cancel', $context), CallbackActions::NAV_MAIN_MENU);

        return $this->display($context, $messageId, $text, $keyboard->toArray());
    }

    public function showProgress(TelegramFamilyMemberContext $context, ?int $messageId): int
    {
        return $this->display(
            $context,
            $messageId,
            $this->trans('expense.report.checking_rates', $context),
            ['inline_keyboard' => []],
        );
    }

    private function pairSummary(
        ExpenseReportRateRequirement $requirement,
        ExpenseReportSession $session,
        ?ExpenseReportRateChoice $choice,
        TelegramFamilyMemberContext $context,
    ): string {
        if ($choice === null) {
            $selection = $this->trans('expense.report.automatic_selected', $context);
        } else {
            $selection = match ($choice->type) {
                ExpenseReportRateChoiceType::MANUAL => $this->trans('expense.report.manual_selected', $context, [
                    '%{rate}' => (string) ($choice->manualRate ?? throw new LogicException('Manual report rate is missing.')),
                ]),
                ExpenseReportRateChoiceType::UNCONVERTED => $this->trans('expense.report.unconverted_selected', $context),
                default => $this->trans('expense.report.automatic_selected', $context),
            };
        }

        return $this->trans('expense.report.rate_pair', $context, [
            '%{source}' => (string) $requirement->sourceCurrency,
            '%{target}' => (string) $session->reportingCurrency,
            '%{count}' => (string) $requirement->expenseCount,
            '%{selection}' => $selection,
        ]);
    }

    private function groupingLabel(ReportTimeGrouping $grouping, TelegramFamilyMemberContext $context): string
    {
        return $this->trans($this->groupingKey($grouping), $context);
    }

    private function groupingKey(ReportTimeGrouping $grouping): string
    {
        return match ($grouping) {
            ReportTimeGrouping::ENTIRE_PERIOD => 'expense.report.group_entire_period',
            ReportTimeGrouping::MONTH => 'expense.report.group_month',
            ReportTimeGrouping::WEEK => 'expense.report.group_week',
            ReportTimeGrouping::DAY => 'expense.report.group_day',
        };
    }

    private function monthName(int $month, int $year, TelegramFamilyMemberContext $context): string
    {
        $date = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new DateTimeZone('UTC'));
        $formatter = new IntlDateFormatter(
            $context->language,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            'UTC',
            IntlDateFormatter::GREGORIAN,
            'LLLL',
        );
        $name = $formatter->format($date);

        return is_string($name) ? ucfirst($name) : $date->format('m');
    }

    private function addButton(
        InlineKeyboardBuilder $keyboard,
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        string $translationKeyOrText,
        string $action,
        ?string $value = null,
    ): void {
        $text = str_starts_with($translationKeyOrText, 'expense.report.')
            ? $this->trans($translationKeyOrText, $context)
            : $translationKeyOrText;
        $keyboard->button(
            $text,
            $this->callbackData->build($action, $session->id, $session->revision, $value),
        );
    }

    /** @param array<string, mixed> $keyboard */
    private function display(
        TelegramFamilyMemberContext $context,
        ?int $messageId,
        string $text,
        array $keyboard,
    ): int {
        if ($messageId === null) {
            $response = $this->telegramClient->sendMessage($context->chatId, $text, $keyboard);
            $result = $response['result'] ?? null;
            if (is_array($result) && is_int($result['message_id'] ?? null)) {
                return $result['message_id'];
            }

            throw new \RuntimeException('Telegram did not return the expense report message ID.');
        }

        return $this->telegramClient->editMessageOrReplace(
            $context->chatId,
            $messageId,
            $text,
            $keyboard,
            $text,
        );
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, TelegramFamilyMemberContext $context, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $context->language);
    }
}
