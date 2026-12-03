<?php

namespace App\Core\Infrastructure\Pagination\Redis;

use App\Core\Application\Pagination\KeysetCursor;
use App\Core\Application\Pagination\PaginationCursorStoreInterface;
use App\Core\Application\Pagination\PaginationScope;
use Predis\ClientInterface;
use Random\RandomException;
use RuntimeException;

final readonly class RedisPaginationCursorStore implements PaginationCursorStoreInterface
{
    private const string PREFIX = 'telegram:pagination:cursor:';
    private const int DEFAULT_TTL = 86400;

    public function __construct(
        private ClientInterface $redis,
        private int $ttlSeconds = self::DEFAULT_TTL,
    ) {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('Pagination cursor TTL must be positive.');
        }
    }

    /**
     * @throws RandomException
     */
    #[\Override]
    public function store(PaginationScope $scope, KeysetCursor $cursor): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $payload = json_encode([
            'scope' => $scope->cursorFingerprint(),
            'cursor' => $cursor->toArray(),
        ], JSON_THROW_ON_ERROR);

        if ((string) $this->redis->setex(self::PREFIX . $token, $this->ttlSeconds, $payload) !== 'OK') {
            throw new RuntimeException('Redis did not confirm pagination cursor storage.');
        }

        return $token;
    }

    #[\Override]
    public function load(string $token, PaginationScope $scope): ?KeysetCursor
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            return null;
        }

        $payload = $this->redis->get(self::PREFIX . $token);
        if (!is_string($payload)) {
            return null;
        }

        $decoded = json_decode($payload, true);
        if (
            !is_array($decoded)
            || !is_string($decoded['scope'] ?? null)
            || !hash_equals($scope->cursorFingerprint(), $decoded['scope'])
            || !is_array($decoded['cursor'] ?? null)
        ) {
            return null;
        }

        return KeysetCursor::fromArray($decoded['cursor']);
    }
}
