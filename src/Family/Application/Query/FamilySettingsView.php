<?php

namespace App\Family\Application\Query;

use App\Core\Domain\ValueObject\FamilyId;
use App\Family\Domain\Entity\Family;

final readonly class FamilySettingsView
{
    /**
     * @param non-empty-string $timezone
     */
    public function __construct(
        public FamilyId $familyId,
        public string $name,
        public string $timezone,
        public string $defaultExpenseCurrency,
        public string $reportingCurrency,
        public ?string $defaultExchangeRateProvider,
        public ?string $countryCode,
    ) {}

    public static function fromFamily(Family $family): self
    {
        return new self(
            familyId: $family->getId(),
            name: (string) $family->getName(),
            timezone: (string) $family->getTimezone(),
            defaultExpenseCurrency: (string) $family->getDefaultExpenseCurrency(),
            reportingCurrency: (string) $family->getReportingCurrency(),
            defaultExchangeRateProvider: $family->getDefaultExchangeRateProvider()?->id,
            countryCode: $family->getCountryCode() !== null ? (string) $family->getCountryCode() : null,
        );
    }
}
