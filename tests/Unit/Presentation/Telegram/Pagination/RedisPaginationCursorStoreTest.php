<?php

namespace App\Tests\Unit\Presentation\Telegram\Pagination;

use App\Core\Application\Pagination\KeysetCursor;
use App\Core\Application\Pagination\KeysetTraversalDirection;
use App\Core\Application\Pagination\PaginationScope;
use App\Core\Domain\ValueObject\FamilyId;
use App\Core\Domain\ValueObject\UserId;
use App\Core\Infrastructure\Pagination\Redis\RedisPaginationCursorStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;

#[CoversClass(RedisPaginationCursorStore::class)]
final class RedisPaginationCursorStoreTest extends TestCase
{
    public function testStoresOpaqueCursorWithTtlAndEnforcesScopeOnLoad(): void
    {
        $familyId = FamilyId::generate();
        $userId = UserId::generate();
        $scope = new PaginationScope($familyId, $userId, 'filters-a', 'sort-a');
        $otherScope = new PaginationScope($familyId, $userId, 'filters-b', 'sort-a');
        $storedPayload = '';
        $setArguments = [];
        $redis = $this->createMock(ClientInterface::class);
        $redis
            ->expects(self::exactly(3))
            ->method('__call')
            ->willReturnCallback(
                function (string $method, array $arguments) use (&$storedPayload, &$setArguments): mixed {
                    if ($method === 'setex') {
                        $setArguments = $arguments;
                        $storedPayload = (string) $arguments[2];

                        return 'OK';
                    }

                    if ($method === 'get') {
                        return $storedPayload;
                    }

                    throw new \LogicException(sprintf('Unexpected Redis command "%s".', $method));
                },
            );

        $store = new RedisPaginationCursorStore($redis, 300);
        $cursor = new KeysetCursor(['2026-12-01', 'expense-id'], KeysetTraversalDirection::FORWARD, 2, 20);
        $token = $store->store($scope, $cursor);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $token);
        self::assertSame('telegram:pagination:cursor:' . $token, $setArguments[0]);
        self::assertSame(300, $setArguments[1]);
        self::assertEquals($cursor, $store->load($token, $scope));
        self::assertNull($store->load($token, $otherScope));
    }

    public function testRejectsMalformedCursorTokensWithoutReadingRedis(): void
    {
        $redis = $this->createMock(ClientInterface::class);
        $redis->expects(self::never())->method('__call');
        $store = new RedisPaginationCursorStore($redis);
        $scope = new PaginationScope(FamilyId::generate(), UserId::generate(), 'filters', 'sort');

        self::assertNull($store->load('not-an-opaque-token', $scope));
    }
}
