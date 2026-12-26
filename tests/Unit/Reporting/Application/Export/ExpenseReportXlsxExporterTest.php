<?php

namespace App\Tests\Unit\Reporting\Application\Export;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Reporting\Application\Export\ExpenseReportXlsxExporter;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRow;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ExpenseReportXlsxExporterTest extends TestCase
{
    public function testExportContainsSummaryAggregateBreakdownAndExactRateDetails(): void
    {
        $currency = CurrencyCode::fromString('PLN');
        $result = new ExpenseReportAggregate(
            '2026-03-01',
            '2026-03-31',
            $currency,
            ReportTimeGrouping::DAY,
            true,
            true,
            MoneyAmount::fromMinorUnitsAllowZero('12345', $currency),
            2,
            1,
            [
                new ExpenseReportRow(
                    '2026-03-01',
                    '2026-03-01',
                    null,
                    '=HYPERLINK("https://example.test")',
                    null,
                    'Coffee',
                    MoneyAmount::fromMinorUnitsAllowZero('12345', $currency),
                    1,
                ),
                new ExpenseReportRow(
                    null,
                    null,
                    null,
                    null,
                    null,
                    null,
                    MoneyAmount::fromMinorUnitsAllowZero('999999999999999999999999', $currency),
                    0,
                ),
            ],
            [new ExpenseReportRateDetail(
                CurrencyCode::fromString('EUR'),
                $currency,
                '4.250000000000000001',
                null,
                'ECB',
                'NBP',
                true,
                ReportRateBasis::AUTOMATIC_HISTORICAL,
                'automatic',
            )],
        );

        $contents = (new ExpenseReportXlsxExporter())->export($result);
        $path = tempnam(sys_get_temp_dir(), 'expense-report-xlsx-test-');
        self::assertNotFalse($path);

        try {
            self::assertSame(strlen($contents), file_put_contents($path, $contents));
            $reader = new Reader();
            $reader->open($path);
            $sheets = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
                $sheets[$sheet->getName()] = $rows;
            }
            $reader->close();

            self::assertSame(['Summary', 'Breakdown', 'Rate details'], array_keys($sheets));
            self::assertSame(123.45, $sheets['Summary'][7][1]);
            self::assertSame('Report total is incomplete: 1 expense(s) were not converted.', $sheets['Summary'][11][1]);
            self::assertSame(123.45, $sheets['Breakdown'][1][4]);
            self::assertSame('9999999999999999999999.99', $sheets['Breakdown'][2][4]);
            self::assertSame('=HYPERLINK("https://example.test")', $sheets['Breakdown'][1][2]);
            self::assertSame('4.250000000000000001', $sheets['Rate details'][1][2]);

            $archive = new ZipArchive();
            self::assertTrue($archive->open($path));
            $styles = $archive->getFromName('xl/styles.xml');
            self::assertIsString($styles);
            self::assertStringContainsString('numFmtId="4"', $styles);
            $archive->close();
        } finally {
            unlink($path);
        }
    }
}
