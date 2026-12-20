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
use LogicException;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseReportRateChoiceScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private ExpenseReportCallbackData $callbackData,
    ) {}

    /** @param list<string> $unavailableCurrencies */
    public function showRateChoices(
        TelegramFamilyMemberContext $context,
        ExpenseReportSession $session,
        ExpenseReportRateRequirements $requirements,
        ?int $messageId,
        array $unavailableCurrencies = [],
    ): int {
        $text = $this->trans('expense.report.rate_choices_title', $context, [
            '%{currency}' => (string) $session->reportingCurrency,
        ]);
        $keyboard = new InlineKeyboardBuilder();
        foreach ($requirements->requirements as $requirement) {
            $choice = $session->choiceFor($requirement->sourceCurrency);
            $text .= "\n\n" . $this->pairSummary($requirement, $session, $choice, $context);
            if (in_array((string) $requirement->sourceCurrency, $unavailableCurrencies, true)) {
                $text .= "\n" . $this->trans('expense.report.rate_unavailable', $context);
            }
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
            if (in_array((string) $requirement->sourceCurrency, $unavailableCurrencies, true)) {
                $this->addButton(
                    $keyboard,
                    $context,
                    $session,
                    'expense.report.unconverted',
                    'u',
                    (string) $requirement->sourceCurrency,
                );
            }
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

            throw new RuntimeException('Telegram did not return the expense report message ID.');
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
