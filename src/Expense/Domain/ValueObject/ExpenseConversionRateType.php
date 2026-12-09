<?php

namespace App\Expense\Domain\ValueObject;

enum ExpenseConversionRateType: string
{
    case AUTOMATIC = 'automatic';
    case MANUAL = 'manual';
}
