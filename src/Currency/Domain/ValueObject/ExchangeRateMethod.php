<?php

namespace App\Currency\Domain\ValueObject;

enum ExchangeRateMethod: string
{
    case DIRECT = 'direct';
    case CROSS_RATE = 'cross_rate';
}
