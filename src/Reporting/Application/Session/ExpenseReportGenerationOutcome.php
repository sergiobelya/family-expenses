<?php

namespace App\Reporting\Application\Session;

use App\Core\Domain\ValueObject\CurrencyCode;
use App\Reporting\Application\Result\ExpenseReportAggregate;
use InvalidArgumentException;

final readonly class ExpenseReportGenerationOutcome
{
    /**
     * @param list<CurrencyCode> $unavailableCurrencies
     */
    public function __construct(
        public ExpenseReportGenerationStatus $status,
        public ?ExpenseReportAggregate $aggregate = null,
        public array $unavailableCurrencies = [],
        public ?string $providerId = null,
        public ?string $timezone = null,
    ) {
        if (($status === ExpenseReportGenerationStatus::GENERATED) !== ($aggregate !== null)) {
            throw new InvalidArgumentException('Expense report generation outcome has invalid aggregate data.');
        }
        if ($status !== ExpenseReportGenerationStatus::RATE_UNAVAILABLE && $unavailableCurrencies !== []) {
            throw new InvalidArgumentException('Unavailable currencies require an unavailable-rate outcome.');
        }
    }

    public function withRateContext(?string $providerId, ?string $timezone): self
    {
        return new self(
            $this->status,
            $this->aggregate,
            $this->unavailableCurrencies,
            $providerId,
            $timezone,
        );
    }

    /** @return array<string, mixed> */
    public function toPayload(ExpenseReportAggregateSerializer $serializer): array
    {
        return [
            'status' => $this->status->value,
            'aggregate' => $this->aggregate === null ? null : $serializer->serialize($this->aggregate),
            'unavailable_currencies' => array_map(static fn(CurrencyCode $currency): string => (string) $currency, $this->unavailableCurrencies),
            'provider_id' => $this->providerId,
            'timezone' => $this->timezone,
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload, ExpenseReportAggregateSerializer $serializer): self
    {
        $statusValue = $payload['status'] ?? null;
        $aggregate = $payload['aggregate'] ?? null;
        $unavailableCurrencies = $payload['unavailable_currencies'] ?? null;
        $providerId = $payload['provider_id'] ?? null;
        $timezone = $payload['timezone'] ?? null;
        $status = is_string($statusValue) ? ExpenseReportGenerationStatus::tryFrom($statusValue) : null;
        if (
            $status === null
            || ($aggregate !== null && !is_array($aggregate))
            || !is_array($unavailableCurrencies)
            || !array_is_list($unavailableCurrencies)
            || ($providerId !== null && !is_string($providerId))
            || ($timezone !== null && !is_string($timezone))
        ) {
            throw new InvalidArgumentException('Invalid expense report generation outcome payload.');
        }
        foreach ($unavailableCurrencies as $currency) {
            if (!is_string($currency)) {
                throw new InvalidArgumentException('Invalid unavailable report currency.');
            }
        }

        return new self(
            $status,
            $aggregate === null ? null : $serializer->deserialize($aggregate),
            array_map(CurrencyCode::fromString(...), $unavailableCurrencies),
            $providerId,
            $timezone,
        );
    }
}
