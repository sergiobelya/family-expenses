<?php

namespace App\Reporting\Application\Export;

use App\Core\Domain\ValueObject\MoneyAmount;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRow;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

final readonly class ExpenseReportXlsxExporter implements ExpenseReportXlsxExporterInterface
{
    #[\Override]
    public function export(ExpenseReportAggregate $result): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to allocate XLSX export stream.');
        }

        $writer = new Writer(new Options(SHOULD_USE_INLINE_STRINGS: false));
        try {
            $writer->openToStream($stream);
            $this->writeSummary($writer, $result);
            $this->writeBreakdown($writer, $result);
            $this->writeRateDetails($writer, $result->rateDetails);
            $writer->close();
            rewind($stream);
            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new RuntimeException('Unable to read XLSX export stream.');
            }

            return $contents;
        } finally {
            $writer->close();
            fclose($stream);
        }
    }

    private function writeSummary(Writer $writer, ExpenseReportAggregate $result): void
    {
        $sheet = $writer->getCurrentSheet()->setName('Summary');
        $sheet->setColumnWidth(30, 1);
        $sheet->setColumnWidth(26, 2);
        $writer->addRow(Row::fromValuesWithStyle(['Expense report'], $this->titleStyle(), detectFormulas: false));
        $this->writeLabelValue($writer, 'Period start', $result->periodStart);
        $this->writeLabelValue($writer, 'Period end', $result->periodEnd);
        $this->writeLabelValue($writer, 'Reporting currency', (string) $result->reportingCurrency);
        $this->writeLabelValue($writer, 'Time grouping', $result->timeGrouping->value);
        $this->writeLabelValue($writer, 'Grouped by store', $result->groupByStore ? 'Yes' : 'No');
        $this->writeLabelValue($writer, 'Grouped by category', $result->groupByCategory ? 'Yes' : 'No');
        $writer->addRow(Row::fromValuesWithStyles(
            ['Converted subtotal', $this->numericMoneyValue($result->convertedSubtotal)],
            [1 => $this->moneyStyle((string) $result->reportingCurrency)],
            detectFormulas: false,
        ));
        $this->writeLabelValue($writer, 'Expense count', $result->expenseCount);
        $this->writeLabelValue($writer, 'Unconverted expense count', $result->unconvertedExpenseCount);
        $this->writeLabelValue($writer, 'Result completeness', $result->isComplete() ? 'Complete' : 'Incomplete');
        if (!$result->isComplete()) {
            $this->writeLabelValue(
                $writer,
                'Disclosure',
                sprintf('Report total is incomplete: %d expense(s) were not converted.', $result->unconvertedExpenseCount),
            );
        }
    }

    private function writeBreakdown(Writer $writer, ExpenseReportAggregate $result): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent()->setName('Breakdown');
        foreach ([18, 18, 30, 30, 18, 12, 22] as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }
        $writer->addRow(Row::fromValuesWithStyle([
            'Bucket start',
            'Bucket end',
            'Store',
            'Category',
            'Amount',
            'Currency',
            'Unconverted expenses',
        ], $this->headerStyle(), detectFormulas: false));

        foreach ($result->rows as $row) {
            $this->writeBreakdownRow($writer, $row);
        }
    }

    private function writeBreakdownRow(Writer $writer, ExpenseReportRow $row): void
    {
        $writer->addRow(Row::fromValuesWithStyles([
            $row->bucketStart ?? '',
            $row->bucketEnd ?? '',
            $row->storeName ?? '',
            $row->categoryName ?? '',
            $this->numericMoneyValue($row->amount),
            (string) $row->amount->getCurrency(),
            $row->unconvertedExpenseCount,
        ], [4 => $this->moneyStyle((string) $row->amount->getCurrency())], detectFormulas: false));
    }

    /** @param list<ExpenseReportRateDetail> $rateDetails */
    private function writeRateDetails(Writer $writer, array $rateDetails): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent()->setName('Rate details');
        foreach ([18, 18, 20, 28, 18, 22, 22, 22, 16, 42] as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }
        $writer->addRow(Row::fromValuesWithStyle([
            'Source currency',
            'Target currency',
            'Rate',
            'Rate basis',
            'Rate date',
            'Requested provider',
            'Effective source',
            'Provider fallback used',
            'Rate type',
            'Rate scope',
        ], $this->headerStyle(), detectFormulas: false));

        foreach ($rateDetails as $detail) {
            $this->writeRateDetail($writer, $detail);
        }
    }

    private function writeRateDetail(Writer $writer, ExpenseReportRateDetail $detail): void
    {
        $writer->addRow(Row::fromValues([
            (string) $detail->sourceCurrency,
            (string) $detail->targetCurrency,
            $detail->rateUsed,
            $detail->basis->value,
            $detail->rateDate?->format('Y-m-d') ?? '',
            $detail->requestedProvider ?? '',
            $detail->provider ?? '',
            $detail->providerFallbackUsed ? 'Yes' : 'No',
            $detail->rateType,
            $detail->rateType === 'manual' ? 'All expenses in this currency pair' : '',
        ], detectFormulas: false));
    }

    private function writeLabelValue(Writer $writer, string $label, string|int $value): void
    {
        $writer->addRow(Row::fromValuesWithStyles([$label, $value], [0 => $this->labelStyle()], detectFormulas: false));
    }

    private function numericMoneyValue(MoneyAmount $amount): float|string
    {
        $decimal = $amount->toDecimalString();
        $significantDigits = rtrim(ltrim(str_replace('.', '', $decimal), '0'), '0') ?: '0';
        if (strlen($significantDigits) > 15) {
            return $decimal;
        }

        $numeric = (float) $decimal;
        if (!is_finite($numeric)) {
            return $decimal;
        }

        $precision = MoneyAmount::getMaxPrecision($amount->getCurrency()->value);
        $roundTrip = number_format($numeric, $precision, '.', '');
        $roundTrip = $precision === 0 ? $roundTrip : rtrim(rtrim($roundTrip, '0'), '.');

        return $roundTrip === $decimal ? $numeric : $decimal;
    }

    private function titleStyle(): Style
    {
        return new Style(fontBold: true, fontSize: 16, fontColor: Color::DARK_BLUE);
    }

    private function headerStyle(): Style
    {
        return new Style(fontBold: true, fontColor: Color::WHITE, backgroundColor: Color::DARK_BLUE);
    }

    private function labelStyle(): Style
    {
        return new Style(fontBold: true);
    }

    private function moneyStyle(string $currencyCode): Style
    {
        $precision = MoneyAmount::getMaxPrecision($currencyCode);
        $format = $precision === 0 ? '#,##0' : '#,##0.' . str_repeat('0', $precision);

        return new Style(format: $format);
    }
}
