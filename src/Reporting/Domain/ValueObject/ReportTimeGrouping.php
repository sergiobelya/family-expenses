<?php

namespace App\Reporting\Domain\ValueObject;

enum ReportTimeGrouping: string
{
    case ENTIRE_PERIOD = 'entire_period';
    case MONTH = 'month';
    case WEEK = 'week';
    case DAY = 'day';
}
