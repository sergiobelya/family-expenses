<?php

namespace App\Core\Application\Pagination;

use InvalidArgumentException;

final readonly class KeysetCursor
{
    /**
     * @param list<int|float|string|bool> $position
     */
    public function __construct(
        public array $position,
        public KeysetTraversalDirection $direction,
        public int $pageNumber,
        public int $pageSize,
    ) {
        if ($position === [] || $pageNumber < 1 || $pageSize < 1) {
            throw new InvalidArgumentException('A keyset cursor requires a position and positive page values.');
        }

        foreach ($position as $value) {
            if (is_float($value) && !is_finite($value)) {
                throw new InvalidArgumentException('Keyset cursor values must be finite.');
            }
        }
    }

    /**
     * @return array{position: list<int|float|string|bool>, direction: string, page_number: int, page_size: int}
     */
    public function toArray(): array
    {
        return [
            'position' => $this->position,
            'direction' => $this->direction->value,
            'page_number' => $this->pageNumber,
            'page_size' => $this->pageSize,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): ?self
    {
        $direction = is_string($payload['direction'] ?? null)
            ? KeysetTraversalDirection::tryFrom($payload['direction'])
            : null;
        $pageNumber = $payload['page_number'] ?? null;
        $pageSize = $payload['page_size'] ?? null;
        $position = self::positionFromArray($payload['position'] ?? null);

        if (
            $position === null
            || $direction === null
            || !is_int($pageNumber)
            || !is_int($pageSize)
        ) {
            return null;
        }

        try {
            return new self($position, $direction, $pageNumber, $pageSize);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return non-empty-list<int|float|string|bool>|null
     */
    private static function positionFromArray(mixed $value): ?array
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            return null;
        }

        foreach ($value as $item) {
            if (
                (!is_int($item) && !is_float($item) && !is_string($item) && !is_bool($item))
                || (is_float($item) && !is_finite($item))
            ) {
                return null;
            }
        }

        /** @var non-empty-list<int|float|string|bool> $value */
        return $value;
    }
}
