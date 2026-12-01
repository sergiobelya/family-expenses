<?php

namespace App\Tests\Unit\Presentation\Telegram\Pagination;

use App\Core\Application\Pagination\KeysetCursor;
use App\Core\Application\Pagination\KeysetTraversalDirection;
use App\Core\Application\Pagination\PaginationScope;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeysetCursor::class)]
#[CoversClass(PaginationScope::class)]
final class PaginationScopeTest extends TestCase
{
    public function testCursorRoundTripsTypedNonNullPositionValues(): void
    {
        $cursor = new KeysetCursor(
            ['2026-12-01', '00000000-0000-4000-8000-000000000001'],
            KeysetTraversalDirection::FORWARD,
            2,
            20,
        );

        self::assertEquals($cursor, KeysetCursor::fromArray($cursor->toArray()));
    }

    public function testCursorRejectsInvalidOrNullablePositions(): void
    {
        self::assertNull(KeysetCursor::fromArray([
            'position' => ['2026-12-01', null],
            'direction' => 'forward',
            'page_number' => 2,
            'page_size' => 20,
        ]));

        $this->expectException(InvalidArgumentException::class);
        new KeysetCursor(['id'], KeysetTraversalDirection::FORWARD, 0, 20);
    }

    public function testCursorScopeBindsOwnerFamilyFiltersAndSort(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $scope = new PaginationScope($familyId, $userId, 'filters-a', 'sort-a');
        $sameCountDifferentSort = new PaginationScope($familyId, $userId, 'filters-a', 'sort-b');

        self::assertNotSame(
            $scope->cursorFingerprint(),
            (new PaginationScope($familyId, $userId, 'filters-b', 'sort-a'))->cursorFingerprint(),
        );
        self::assertNotSame(
            $scope->cursorFingerprint(),
            (new PaginationScope(FamilyId::generate(), $userId, 'filters-a', 'sort-a'))->cursorFingerprint(),
        );
        self::assertNotSame(
            $scope->cursorFingerprint(),
            (new PaginationScope($familyId, UserId::generate(), 'filters-a', 'sort-a'))->cursorFingerprint(),
        );
        self::assertNotSame($scope->cursorFingerprint(), $sameCountDifferentSort->cursorFingerprint());
        self::assertSame($scope->countFingerprint(), $sameCountDifferentSort->countFingerprint());
    }
}
