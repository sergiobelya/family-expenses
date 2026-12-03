<?php

namespace App\Core\Application\Pagination;

use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use InvalidArgumentException;
use JsonException;

final readonly class PaginationScope
{
    public function __construct(
        public FamilyId $familyId,
        private UserId $ownerId,
        private string $filterFingerprint,
        private string $sortFingerprint,
    ) {
        if ($filterFingerprint === '' || $sortFingerprint === '') {
            throw new InvalidArgumentException('Pagination filter and sort scope values are required.');
        }
    }

    public function cursorFingerprint(): string
    {
        return hash('sha256', $this->encode([
            'family' => $this->familyId->toRfc4122(),
            'owner' => $this->ownerId->toRfc4122(),
            'filters' => $this->filterFingerprint,
            'sort' => $this->sortFingerprint,
        ]));
    }

    public function countFingerprint(): string
    {
        return hash('sha256', $this->encode([
            'family' => $this->familyId->toRfc4122(),
            'filters' => $this->filterFingerprint,
        ]));
    }

    /**
     * @param array<string, string> $scope
     *
     * @throws JsonException
     */
    private function encode(array $scope): string
    {
        return json_encode($scope, JSON_THROW_ON_ERROR);
    }
}
