<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\Client\TelegramApiClientInterface;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use App\Reporting\Application\Export\ExpenseReportExportFormat;
use App\Reporting\Application\Projection\ExpenseReportRateRequirement;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRateRequirements;
use App\Reporting\Application\Result\ExpenseReportRow;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoice;
use App\Reporting\Domain\ValueObject\ExpenseReportRateChoiceType;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseReportResultScreen
{
    public function __construct(
        private TelegramApiClientInterface $telegramClient,
        private TranslatorInterface $translator,
        private ExpenseReportCallbackData $callbackData,
        private ExpenseReportResultPaginator $paginator,
        private ExpenseReportResultTextBuilder $textBuilder,
    ) {}

    public function showReport(
        ExpenseReportSession $session,
        ExpenseReportAggregate $aggregate,
        int $page,
        ?int $messageId,
    ): int {
        $introduction = $this->textBuilder->summary($session, $aggregate);
        $showRows = $this->shouldShowRows($aggregate);
        $rows = $showRows
            ? array_map(fn(ExpenseReportRow $row): string => $this->textBuilder->rowLine($row, $session), $aggregate->rows)
            : [];
        $heading = $showRows ? $this->textBuilder->tableHeading($aggregate, $session) : '';
        $pages = $this->paginator->paginate($introduction, $heading, $rows);
        $page = min(max(0, $page), count($pages) - 1);
        $text = $this->pageText(
            $introduction,
            $heading,
            $pages[$page],
            $page,
            count($pages),
            $session,
        );
        $keyboard = $this->reportKeyboard($session, $page, count($pages));

        return $this->display($session, $messageId, $text, $keyboard);
    }

    public function showRateDetails(
        ExpenseReportSession $session,
        int $page,
        int $returnPage,
        ?int $messageId,
    ): int {
        $aggregate = $session->result;
        if ($aggregate === null) {
            throw new RuntimeException('Expense report result is not available for rate details.');
        }
        $introduction = $this->trans('expense.report.rate_details_title', $session);
        $rows = array_map(
            fn(ExpenseReportRateDetail $detail): string => $this->textBuilder->rateLine($detail, $session),
            $aggregate->rateDetails,
        );
        if ($rows === []) {
            $rows[] = $this->trans('expense.report.no_rate_details', $session);
        }
        $pages = $this->paginator->paginate($introduction, '', $rows);
        $page = min(max(0, $page), count($pages) - 1);
        $text = $this->pageText($introduction, '', $pages[$page], $page, count($pages), $session);
        $keyboard = new InlineKeyboardBuilder();
        $this->addPageButtons($keyboard, $session, 'rd', $page, count($pages), $returnPage);
        $keyboard->row();
        $this->addButton($keyboard, $session, 'expense.report.back_to_report', 'rr', (string) $returnPage);
        $keyboard->row();
        $this->addReportActions($keyboard, $session);

        return $this->display($session, $messageId, $text, $keyboard->toArray());
    }

    /** @param list<string> $unavailableCurrencies */
    public function showUnavailableChoices(
        ExpenseReportSession $session,
        ExpenseReportRateRequirements $requirements,
        array $unavailableCurrencies,
        ?int $messageId,
    ): int {
        $text = $this->trans('expense.report.rate_choices_title', $session, [
            '%{currency}' => (string) $session->reportingCurrency,
        ]);
        $keyboard = new InlineKeyboardBuilder();
        foreach ($requirements->requirements as $requirement) {
            $this->appendRateChoice($text, $keyboard, $session, $requirement, $unavailableCurrencies);
        }
        $this->addButton($keyboard, $session, 'expense.report.automatic_all', 'aa');
        $keyboard->row();
        $this->addButton($keyboard, $session, 'expense.report.generate', 'x');
        $keyboard->row();
        $this->addButton($keyboard, $session, 'expense.report.back_to_settings', 'b');
        $keyboard->button($this->trans('common.main_menu', $session), CallbackActions::NAV_MAIN_MENU);

        return $this->display($session, $messageId, $text, $keyboard->toArray());
    }

    public function showExportChoices(ExpenseReportSession $session, int $returnPage, ?int $messageId): int
    {
        $text = $this->trans('expense.report.export_title', $session);
        $keyboard = new InlineKeyboardBuilder();
        $this->addButton($keyboard, $session, 'expense.report.csv', 'csv', (string) $returnPage);
        $this->addButton($keyboard, $session, 'expense.report.xlsx', 'xl', (string) $returnPage);
        $keyboard->row();
        $this->addButton($keyboard, $session, 'expense.report.back_to_report', 'rr', (string) $returnPage);
        $keyboard->row();
        $keyboard->button($this->trans('common.main_menu', $session), CallbackActions::NAV_MAIN_MENU);

        return $this->display($session, $messageId, $text, $keyboard->toArray());
    }


    public function showExportProgress(
        ExpenseReportSession $session,
        int $returnPage,
        ExpenseReportExportFormat $format,
        ?int $messageId,
    ): int {
        $keyboard = new InlineKeyboardBuilder();
        $this->addButton($keyboard, $session, 'expense.report.check_status', 'st', (string) $returnPage);
        $keyboard->row();
        $this->addButton($keyboard, $session, 'expense.report.back_to_report', 'rr', (string) $returnPage);

        return $this->display(
            $session,
            $messageId,
            $this->trans(
                $format === ExpenseReportExportFormat::CSV
                    ? 'expense.report.export_preparing'
                    : 'expense.report.export_xlsx_preparing',
                $session,
            ),
            $keyboard->toArray(),
        );
    }

    public function showExportFailure(
        ExpenseReportSession $session,
        int $returnPage,
        ExpenseReportExportFormat $format,
        ?int $messageId,
        bool $retryable = true,
        bool $deliveryFailure = false,
    ): int {
        $keyboard = new InlineKeyboardBuilder();
        if ($retryable) {
            $this->addButton(
                $keyboard,
                $session,
                $format === ExpenseReportExportFormat::CSV
                    ? 'expense.report.export_retry'
                    : 'expense.report.export_xlsx_retry',
                'cr',
                (string) $returnPage,
            );
            $keyboard->row();
        }
        $this->addButton($keyboard, $session, 'expense.report.back_to_report', 'rr', (string) $returnPage);

        return $this->display(
            $session,
            $messageId,
            $this->trans(
                !$retryable
                    ? 'expense.report.export_stale'
                    : ($deliveryFailure
                        ? ($format === ExpenseReportExportFormat::CSV
                            ? 'expense.report.export_delivery_failed'
                            : 'expense.report.export_xlsx_delivery_failed')
                        : ($format === ExpenseReportExportFormat::CSV
                            ? 'expense.report.export_failed'
                            : 'expense.report.export_xlsx_failed')),
                $session,
            ),
            $keyboard->toArray(),
        );
    }

    public function showFailure(
        ExpenseReportSession $session,
        ?int $messageId,
        string $messageKey,
        bool $retryable = true,
        bool $hasRateChoices = false,
    ): int {
        $text = $this->trans('expense.report.result_title', $session, [
            '%{family_name}' => htmlspecialchars($session->familyName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ]) . "\n\n" . $this->trans($messageKey, $session);
        $keyboard = new InlineKeyboardBuilder();
        if ($retryable) {
            $this->addButton($keyboard, $session, 'expense.report.retry', 're');
        }
        if ($hasRateChoices) {
            $this->addButton($keyboard, $session, 'expense.report.review_rate_choices', 'r');
        }
        $this->addButton($keyboard, $session, 'expense.report.change_settings', 'cs');
        $keyboard->row();
        $keyboard->button($this->trans('common.main_menu', $session), CallbackActions::NAV_MAIN_MENU);

        return $this->display($session, $messageId, $text, $keyboard->toArray());
    }

    public function showProgress(ExpenseReportSession $session, ?int $messageId): int
    {
        $keyboard = new InlineKeyboardBuilder();
        $this->addButton($keyboard, $session, 'expense.report.check_status', 'st');
        $key = $session->generationStage === ExpenseReportGenerationStage::GENERATING
            ? 'expense.report.generating_report'
            : 'expense.report.checking_rates';

        return $this->display($session, $messageId, $this->trans($key, $session), $keyboard->toArray());
    }


    /** @param list<string> $unavailableCurrencies */
    private function appendRateChoice(
        string &$text,
        InlineKeyboardBuilder $keyboard,
        ExpenseReportSession $session,
        ExpenseReportRateRequirement $requirement,
        array $unavailableCurrencies,
    ): void {
        $source = (string) $requirement->sourceCurrency;
        $choice = $session->choiceFor($requirement->sourceCurrency);
        $selectionKey = match ($choice?->type) {
            ExpenseReportRateChoiceType::MANUAL => 'expense.report.manual_selected',
            ExpenseReportRateChoiceType::UNCONVERTED => 'expense.report.unconverted_selected',
            default => 'expense.report.automatic_selected',
        };
        $selectionParameters = $choice?->type === ExpenseReportRateChoiceType::MANUAL
            ? ['%{rate}' => (string) $choice->manualRate]
            : [];
        $text .= "\n\n" . $this->trans('expense.report.rate_pair', $session, [
            '%{source}' => $source,
            '%{target}' => (string) $session->reportingCurrency,
            '%{count}' => (string) $requirement->expenseCount,
            '%{selection}' => $this->trans($selectionKey, $session, $selectionParameters),
        ]);
        if (in_array($source, $unavailableCurrencies, true)) {
            $text .= "\n" . $this->trans('expense.report.rate_unavailable', $session);
        }
        $this->addButton($keyboard, $session, 'expense.report.automatic', 'a', $source);
        $this->addButton($keyboard, $session, 'expense.report.manual', 'm', $source);
        if (in_array($source, $unavailableCurrencies, true)) {
            $this->addButton($keyboard, $session, 'expense.report.unconverted', 'u', $source);
        }
        $keyboard->row();
    }

    private function shouldShowRows(ExpenseReportAggregate $aggregate): bool
    {
        return $aggregate->timeGrouping !== ReportTimeGrouping::ENTIRE_PERIOD
            || $aggregate->groupByStore
            || $aggregate->groupByCategory;
    }

    /** @param list<string> $rows */
    private function pageText(
        string $introduction,
        string $heading,
        array $rows,
        int $page,
        int $pageCount,
        ExpenseReportSession $session,
    ): string {
        $text = $introduction;
        if ($heading !== '') {
            $text .= "\n\n<b>" . $heading . '</b>';
        }
        if ($rows !== []) {
            $text .= "\n" . implode("\n", $rows);
        }
        if ($pageCount > 1) {
            $text .= "\n\n" . $this->trans('expense.report.page', $session, [
                '%{current}' => (string) ($page + 1),
                '%{total}' => (string) $pageCount,
            ]);
        }

        return $text;
    }

    /** @return array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} */
    private function reportKeyboard(ExpenseReportSession $session, int $page, int $pageCount): array
    {
        $keyboard = new InlineKeyboardBuilder();
        $this->addPageButtons($keyboard, $session, 'pg', $page, $pageCount);
        if ($pageCount > 1) {
            $keyboard->row();
        }
        $this->addButton($keyboard, $session, 'expense.report.rate_details', 'rd', '0-' . $page);
        $this->addButton($keyboard, $session, 'expense.report.export', 'ex', (string) $page);
        $keyboard->row();
        $this->addReportActions($keyboard, $session);

        return $keyboard->toArray();
    }

    private function addReportActions(InlineKeyboardBuilder $keyboard, ExpenseReportSession $session): void
    {
        $this->addButton($keyboard, $session, 'expense.report.change_settings', 'cs');
        $this->addButton($keyboard, $session, 'expense.report.new_report', 'nr');
        $keyboard->row();
        $keyboard->button($this->trans('common.main_menu', $session), CallbackActions::NAV_MAIN_MENU);
    }

    private function addPageButtons(
        InlineKeyboardBuilder $keyboard,
        ExpenseReportSession $session,
        string $action,
        int $page,
        int $pageCount,
        ?int $returnPage = null,
    ): void {
        if ($page > 0) {
            $value = (string) ($page - 1);
            $this->addButton($keyboard, $session, 'expense.report.previous', $action, $returnPage === null ? $value : $value . '-' . $returnPage);
        }
        if ($page + 1 < $pageCount) {
            $value = (string) ($page + 1);
            $this->addButton($keyboard, $session, 'expense.report.next', $action, $returnPage === null ? $value : $value . '-' . $returnPage);
        }
    }

    private function addButton(
        InlineKeyboardBuilder $keyboard,
        ExpenseReportSession $session,
        string $translationKey,
        string $action,
        ?string $value = null,
    ): void {
        $keyboard->button(
            $this->trans($translationKey, $session),
            $this->callbackData->build($action, $session->id, $session->revision, $value),
        );
    }


    /** @param array{inline_keyboard: list<list<array{text: string, callback_data?: string, url?: string}>>} $keyboard */
    private function display(ExpenseReportSession $session, ?int $messageId, string $text, array $keyboard): int
    {
        if ($messageId === null) {
            $response = $this->telegramClient->sendMessage($session->privateChatId, $text, $keyboard);
            $result = $response['result'] ?? null;
            if (($response['ok'] ?? false) !== true || !is_array($result) || !is_int($result['message_id'] ?? null)) {
                throw new RuntimeException('Telegram did not deliver the expense report card.');
            }

            return $result['message_id'];
        }

        return $this->telegramClient->editMessageOrReplace(
            $session->privateChatId,
            $messageId,
            $text,
            $keyboard,
            $text,
        );
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, ExpenseReportSession $session, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $session->language);
    }
}
