<?php

namespace App\Core\Application\Pagination;

use InvalidArgumentException;

/**
 * Keyset order columns must be non-null; the final column must be unique within the family.
 */
final readonly class KeysetDefinition
{
    /**
     * @param list<KeysetOrder> $orders
     */
    public function __construct(
        public string $familyColumn,
        public array $orders,
    ) {
        if (!KeysetOrder::isQualifiedIdentifier($familyColumn)) {
            throw new InvalidArgumentException('The family scope column must be a qualified SQL identifier.');
        }

        if ($orders === []) {
            throw new InvalidArgumentException('Keyset pagination requires at least one ordering column.');
        }

        $aliases = [];
        foreach ($orders as $index => $order) {
            if (isset($aliases[$order->resultAlias])) {
                throw new InvalidArgumentException('Keyset ordering result aliases must be unique.');
            }
            $aliases[$order->resultAlias] = true;

            if ($order->uniqueTieBreaker && $index !== array_key_last($orders)) {
                throw new InvalidArgumentException('The unique keyset tie-breaker must be the final ordering column.');
            }
        }

        if (!$orders[array_key_last($orders)]->uniqueTieBreaker) {
            throw new InvalidArgumentException('Keyset ordering must end with a unique, stable tie-breaker.');
        }
    }
}
