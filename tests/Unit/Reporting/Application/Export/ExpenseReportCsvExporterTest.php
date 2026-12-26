<?php

namespace App\Tests\Unit\Reporting\Application\Export;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\MoneyAmount;
use App\Core\Domain\ValueObject\StoreId;
use App\Reporting\Application\Export\ExpenseReportCsvExporter;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use App\Reporting\Application\Result\ExpenseReportRateDetail;
use App\Reporting\Application\Result\ExpenseReportRow;
use App\Reporting\Domain\ValueObject\ReportRateBasis;
use App\Reporting\Domain\ValueObject\ReportTimeGrouping;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ExpenseReportCsvExporterTest extends TestCase
{
    public function testExportIncludesReportMetadataAggregateRowsRatesAndIncompleteDisclosure(): void
    {
        $pln = CurrencyCode::fromString('PLN');
        $result = new ExpenseReportAggregate(
            '2026-03-01',
            '2026-03-31',
            $pln,
            ReportTimeGrouping::DAY,
            true,
            true,
            MoneyAmount::fromMinorUnitsAllowZero('12345', $pln),
            2,
            1,
            [new ExpenseReportRow(
                '2026-03-01',
                '2026-03-01',
                StoreId::generate(),
                '=HYPERLINK("https://example.test")',
                CategoryId::generate(),
                'Coffee, "beans"',
                MoneyAmount::fromMinorUnitsAllowZero('12345', $pln),
                1,
            )],
            [new ExpenseReportRateDetail(
                CurrencyCode::fromString('EUR'),
                $pln,
                '4.2500',
                new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
                'ECB',
                'NBP',
                true,
                ReportRateBasis::AUTOMATIC_HISTORICAL,
                'automatic',
            ), new ExpenseReportRateDetail(
                CurrencyCode::fromString('USD'),
                $pln,
                '3.9000',
                new DateTimeImmutable('2026-03-01T00:00:00+00:00'),
                null,
                null,
                false,
                ReportRateBasis::MANUAL_OVERRIDE,
                'manual',
            )],
        );

        $csv = (new ExpenseReportCsvExporter())->export($result);

        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString("\r\n", $csv);
        self::assertStringContainsString('Report total is incomplete: 1 expense(s) were not converted.', $csv);
        self::assertStringContainsString('4.2500', $csv);
        self::assertStringContainsString('automatic_historical', $csv);
        self::assertStringContainsString('Requested provider', $csv);
        self::assertStringNotContainsString('person total', strtolower($csv));

        $records = $this->records($csv);
        self::assertContains(
            [
                '2026-03-01',
                '2026-03-01',
                "'=HYPERLINK(\"https://example.test\")",
                'Coffee, "beans"',
                '123.45',
                'PLN',
                '1',
            ],
            $records,
        );
        self::assertContains(
            ['EUR', 'PLN', '4.2500', 'automatic_historical', '2026-03-01', 'NBP', 'ECB', 'Yes', 'automatic', ''],
            $records,
        );
        self::assertContains(
            ['USD', 'PLN', '3.9000', 'manual_override', '2026-03-01', '', '', 'No', 'manual', 'All expenses in this currency pair'],
            $records,
        );
    }

    /** @return list<list<string|null>> */
    private function records(string $csv): array
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, substr($csv, 3));
        rewind($stream);
        $records = [];
        while (true) {
            /** @var non-empty-list<string|null>|false $record */
            $record = fgetcsv($stream, null, ',', '"', '');
            if ($record === false) {
                break;
            }
            $records[] = $record;
        }
        fclose($stream);

        return $records;
    }
}
