<?php

namespace App\Reporting\Application\Export;

use App\Reporting\Application\Result\ExpenseReportAggregate;

interface ExpenseReportXlsxExporterInterface
{
    public function export(ExpenseReportAggregate $result): string;
}
