<?php

namespace App\Reporting\Application\Export;

use App\Reporting\Application\Result\ExpenseReportAggregate;
use RuntimeException;

final readonly class ExpenseReportCsvExporter
{
    public function export(ExpenseReportAggregate $result): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to allocate CSV export stream.');
        }

        try {
            fwrite($stream, "\xEF\xBB\xBF");
            $this->writeRow($stream, ['Expense report']);
            $this->writeRow($stream, ['Period start', $result->periodStart]);
            $this->writeRow($stream, ['Period end', $result->periodEnd]);
            $this->writeRow($stream, ['Reporting currency', (string) $result->reportingCurrency]);
            $this->writeRow($stream, ['Time grouping', $result->timeGrouping->value]);
            $this->writeRow($stream, ['Grouped by store', $result->groupByStore ? 'Yes' : 'No']);
            $this->writeRow($stream, ['Grouped by category', $result->groupByCategory ? 'Yes' : 'No']);
            $this->writeRow($stream, ['Converted subtotal', $result->convertedSubtotal->toDecimalString()]);
            $this->writeRow($stream, ['Expense count', (string) $result->expenseCount]);
            $this->writeRow($stream, ['Unconverted expense count', (string) $result->unconvertedExpenseCount]);
            $this->writeRow($stream, ['Result completeness', $result->isComplete() ? 'Complete' : 'Incomplete']);
            if (!$result->isComplete()) {
                $this->writeRow($stream, [
                    'Disclosure',
                    sprintf(
                        'Report total is incomplete: %d expense(s) were not converted.',
                        $result->unconvertedExpenseCount,
                    ),
                ]);
            }

            $this->writeRow($stream, []);
            $this->writeRow($stream, [
                'Bucket start',
                'Bucket end',
                'Store',
                'Category',
                'Amount',
                'Currency',
                'Unconverted expenses',
            ]);
            foreach ($result->rows as $row) {
                $this->writeRow($stream, [
                    $row->bucketStart ?? '',
                    $row->bucketEnd ?? '',
                    $this->safeText($row->storeName ?? ''),
                    $this->safeText($row->categoryName ?? ''),
                    $row->amount->toDecimalString(),
                    (string) $row->amount->getCurrency(),
                    (string) $row->unconvertedExpenseCount,
                ]);
            }

            $this->writeRow($stream, []);
            $this->writeRow($stream, ['Rate details']);
            $this->writeRow($stream, [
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
            ]);
            foreach ($result->rateDetails as $detail) {
                $this->writeRow($stream, [
                    (string) $detail->sourceCurrency,
                    (string) $detail->targetCurrency,
                    $detail->rateUsed,
                    $detail->basis->value,
                    $detail->rateDate?->format('Y-m-d') ?? '',
                    $this->safeText($detail->requestedProvider ?? ''),
                    $this->safeText($detail->provider ?? ''),
                    $detail->providerFallbackUsed ? 'Yes' : 'No',
                    $detail->rateType,
                    $detail->rateType === 'manual'
                        ? 'All expenses in this currency pair'
                        : '',
                ]);
            }

            rewind($stream);
            $csv = stream_get_contents($stream);
            if ($csv === false) {
                throw new RuntimeException('Unable to read CSV export stream.');
            }

            return $csv;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     * @param list<string> $fields
     */
    private function writeRow($stream, array $fields): void
    {
        if (fputcsv($stream, $fields, ',', '"', '', "\r\n") === false) {
            throw new RuntimeException('Unable to write CSV export row.');
        }
    }

    private function safeText(string $value): string
    {
        return preg_match('/\A[ \t\r\n]*[=+@-]/', $value) === 1 ? "'" . $value : $value;
    }
}
