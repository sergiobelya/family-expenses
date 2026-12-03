<?php

namespace App\Tests\Unit\Presentation\Telegram\Pagination;

use App\Core\Application\Pagination\KeysetDefinition;
use App\Core\Application\Pagination\KeysetOrder;
use App\Core\Application\Pagination\PaginationSortDirection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeysetDefinition::class)]
#[CoversClass(KeysetOrder::class)]
final class KeysetDefinitionTest extends TestCase
{
    public function testRequiresAUniqueStableFinalTieBreaker(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new KeysetDefinition('e.family_id', [
            new KeysetOrder('e.purchase_date', 'cursor_date', PaginationSortDirection::DESC),
        ]);
    }

    public function testRejectsUnsafeIdentifiers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new KeysetOrder('e.purchase_date; DROP TABLE expenses', 'cursor_date', PaginationSortDirection::DESC);
    }

    public function testAcceptsStableMultiColumnOrder(): void
    {
        $definition = new KeysetDefinition('e.family_id', [
            new KeysetOrder('e.purchase_date', 'cursor_date', PaginationSortDirection::DESC),
            new KeysetOrder('e.id', 'cursor_id', PaginationSortDirection::DESC, true),
        ]);

        self::assertCount(2, $definition->orders);
    }
}
