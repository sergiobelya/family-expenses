<?php

namespace App\Reporting\Domain\ValueObject;

enum ExpenseReportStatus: string
{
    case DRAFT = 'draft';
    case GENERATING = 'generating';
    case GENERATED = 'generated';
    case FAILED = 'failed';
}
