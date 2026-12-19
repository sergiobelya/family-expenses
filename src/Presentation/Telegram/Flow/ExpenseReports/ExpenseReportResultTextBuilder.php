<?php

namespace App\Presentation\Telegram\Flow\ExpenseReports;

use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRow;
use App\Reporting\Application\Session\ExpenseReportRateChoice;
use App\Reporting\Application\Session\ExpenseReportRateChoiceType;
use App\Reporting\Application\Session\ExpenseReportSession;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use LogicException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExpenseReportResultTextBuilder
{
    public function __construct(private TranslatorInterface $translator) {}

    public function summary(ExpenseReportSession $session, ExpenseReportAggregate $aggregate): string
    {
        $text = $this->trans('expense.report.result_title', $session, [
            '%{family_name}' => htmlspecialchars($session->familyName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ]) . "\n" . $this->trans('expense.report.summary', $session, [
            '%{period_start}' => $aggregate->periodStart,
            '%{period_end}' => $aggregate->periodEnd,
            '%{currency}' => (string) $aggregate->reportingCurrency,
            '%{grouping}' => $this->groupingLabel($aggregate->timeGrouping, $session),
        ]) . "\n" . $this->trans(
            $aggregate->isComplete() ? 'expense.report.total' : 'expense.report.converted_subtotal',
            $session,
            [
                '%{amount}' => $aggregate->convertedSubtotal->toDecimalString(),
                '%{currency}' => (string) $aggregate->reportingCurrency,
            ],
        );

        if (!$aggregate->isComplete()) {
            $text .= "\n" . $this->trans('expense.report.incomplete_total', $session, [
                '%{count}' => (string) $aggregate->unconvertedExpenseCount,
            ]);
        }

        $manualChoices = array_filter(
            $session->rateChoices,
            static fn(ExpenseReportRateChoice $choice): bool => $choice->type === ExpenseReportRateChoiceType::MANUAL,
        );
        if ($manualChoices !== []) {
            $pairs = array_map(static fn(ExpenseReportRateChoice $choice): string => sprintf(
                '%s → %s (%s)',
                $choice->sourceCurrency,
                $choice->targetCurrency,
                $choice->manualRate ?? throw new LogicException('Manual report rate is missing.'),
            ), $manualChoices);
            $text .= "\n" . $this->trans('expense.report.manual_overrides', $session, [
                '%{pairs}' => implode(', ', $pairs),
            ]);
        }

        return $text;
    }

    public function rowLine(ExpenseReportRow $row, ExpenseReportSession $session): string
    {
        $parts = [];
        if ($row->bucketStart !== null) {
            $parts[] = $row->bucketEnd !== null && $row->bucketEnd !== $row->bucketStart
                ? $this->formatBucket($row->bucketStart, $session) . ' – ' . $this->formatBucket($row->bucketEnd, $session)
                : $this->formatBucket($row->bucketStart, $session);
        }
        if ($row->storeName !== null) {
            $parts[] = $this->trans('expense.report.store_value', $session, [
                '%{name}' => htmlspecialchars($row->storeName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ]);
        }
        if ($row->categoryName !== null) {
            $parts[] = $this->trans('expense.report.category_value', $session, [
                '%{name}' => htmlspecialchars($row->categoryName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ]);
        }
        $parts[] = $row->amount->toDecimalString();
        if ($row->unconvertedExpenseCount > 0) {
            $parts[] = $this->trans('expense.report.row_unconverted', $session, [
                '%{count}' => (string) $row->unconvertedExpenseCount,
            ]);
        }

        return '• ' . implode(' · ', $parts);
    }

    public function tableHeading(ExpenseReportAggregate $aggregate, ExpenseReportSession $session): string
    {
        $columns = [];
        if ($aggregate->timeGrouping !== ReportTimeGrouping::ENTIRE_PERIOD) {
            $columns[] = $this->trans('expense.report.column_period', $session);
        }
        if ($aggregate->groupByStore) {
            $columns[] = $this->trans('expense.report.column_store', $session);
        }
        if ($aggregate->groupByCategory) {
            $columns[] = $this->trans('expense.report.column_category', $session);
        }
        $columns[] = $this->trans('expense.report.column_amount', $session);
        if ($aggregate->unconvertedExpenseCount > 0) {
            $columns[] = $this->trans('expense.report.column_unconverted', $session);
        }

        return implode(' · ', $columns);
    }

    public function rateLine(ExpenseReportRateDetail $detail, ExpenseReportSession $session): string
    {
        return $this->trans('expense.report.rate_detail_line', $session, [
            '%{source}' => (string) $detail->sourceCurrency,
            '%{target}' => (string) $detail->targetCurrency,
            '%{rate}' => $detail->rateUsed,
            '%{basis}' => $this->basisLabel($detail->basis, $session),
            '%{date}' => $detail->rateDate?->format('Y-m-d') ?? $this->trans('expense.report.date_not_recorded', $session),
            '%{provider}' => $detail->provider ?? $this->trans('expense.report.unknown_provider', $session),
            '%{requested_provider}' => $detail->requestedProvider ?? $this->trans('expense.report.blended_source', $session),
            '%{fallback}' => $detail->providerFallbackUsed
                ? $this->trans('expense.report.fallback_used', $session)
                : $this->trans('expense.report.fallback_not_used', $session),
        ]);
    }

    private function groupingLabel(ReportTimeGrouping $grouping, ExpenseReportSession $session): string
    {
        return $this->trans(match ($grouping) {
            ReportTimeGrouping::ENTIRE_PERIOD => 'expense.report.group_entire_period',
            ReportTimeGrouping::MONTH => 'expense.report.group_month',
            ReportTimeGrouping::WEEK => 'expense.report.group_week',
            ReportTimeGrouping::DAY => 'expense.report.group_day',
        }, $session);
    }

    private function basisLabel(ReportRateBasis $basis, ExpenseReportSession $session): string
    {
        return $this->trans(match ($basis) {
            ReportRateBasis::SAVED => 'expense.report.basis_saved',
            ReportRateBasis::AUTOMATIC_HISTORICAL => 'expense.report.basis_historical',
            ReportRateBasis::CURRENT_RATE_FALLBACK => 'expense.report.basis_current_fallback',
            ReportRateBasis::MANUAL_OVERRIDE => 'expense.report.basis_manual',
        }, $session);
    }

    private function formatBucket(string $date, ExpenseReportSession $session): string
    {
        $dateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($dateValue === false || $dateValue->format('Y-m-d') !== $date) {
            return $date;
        }
        $formatter = new IntlDateFormatter(
            $session->language,
            IntlDateFormatter::MEDIUM,
            IntlDateFormatter::NONE,
            'UTC',
        );

        return $formatter->format($dateValue) ?: $date;
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, ExpenseReportSession $session, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $session->language);
    }
}
