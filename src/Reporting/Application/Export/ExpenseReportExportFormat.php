<?php

namespace App\Reporting\Application\Export;

enum ExpenseReportExportFormat: string
{
    case CSV = 'csv';
    case XLSX = 'xlsx';

    public function commandType(): string
    {
        return 'reports.export.' . $this->value;
    }

    public static function tryFromCommandType(string $commandType): ?self
    {
        foreach (self::cases() as $format) {
            if ($format->commandType() === $commandType) {
                return $format;
            }
        }

        return null;
    }

    public function extension(): string
    {
        return $this->value;
    }

    public function mimeType(): string
    {
        return match ($this) {
            self::CSV => 'text/csv; charset=utf-8',
            self::XLSX => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }
}
