<?php

namespace App\Reporting\Application\Message;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Reporting\Domain\Calculation\ExpenseReportCalculationResult;
use InvalidArgumentException;

final readonly class ExpenseReportProcessingOutcome
{
    /**
     * @param list<CurrencyCode> $unavailableCurrencies
     */
    public function __construct(
        public ExpenseReportProcessingStatus $status,
        public ?ExpenseReportCalculationResult $calculationResult = null,
        public array $unavailableCurrencies = [],
    ) {
        if (($status === ExpenseReportProcessingStatus::GENERATED) !== ($calculationResult !== null)) {
            throw new InvalidArgumentException('Report processing outcome has invalid calculation result.');
        }
        if ($status !== ExpenseReportProcessingStatus::RATE_UNAVAILABLE && $unavailableCurrencies !== []) {
            throw new InvalidArgumentException('Unavailable currencies require an unavailable-rate result.');
        }
    }

    /**
     * @return array{status: string, unavailable_currencies: list<string>}
     */
    public function toPayload(): array
    {
        return [
            'status' => $this->status->value,
            'unavailable_currencies' => array_map(
                static fn(CurrencyCode $currency): string => (string) $currency,
                $this->unavailableCurrencies,
            ),
        ];
    }
}
