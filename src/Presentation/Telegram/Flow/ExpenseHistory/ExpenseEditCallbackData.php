<?php

namespace App\Presentation\Telegram\Flow\ExpenseHistory;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use App\Presentation\Telegram\CallbackActions;
use Symfony\Component\Uid\Uuid;

final readonly class ExpenseEditCallbackData
{
    /**
     * @return array{token: string, revision: int, action: string}|null
     */
    public function parse(?string $data): ?array
    {
        if ($data === null || strlen($data) > 64
            || preg_match('/^eh:x:([a-f0-9]{24}):(\d+):([A-Za-z0-9:_-]+)$/', $data, $matches) !== 1
        ) {
            return null;
        }

        return ['token' => $matches[1], 'revision' => (int) $matches[2], 'action' => $matches[3]];
    }

    /** @param array{token: string, revision: int, action: string} $callback */
    public function matches(array $callback, ExpenseEditSession $session): bool
    {
        return hash_equals($session->token, $callback['token'])
            && $session->revision === $callback['revision'];
    }

    public function forSession(ExpenseEditSession $session, string $action): string
    {
        return CallbackActions::EXPENSE_HISTORY_EDIT_SESSION_PREFIX
            . $session->token . ':' . $session->revision . ':' . $action;
    }

    public function forStore(ExpenseEditSession $session, StoreId $storeId): string
    {
        return $this->forSession($session, 's:' . $this->encode($storeId->toUuid()->toBinary()));
    }

    public function forCategory(ExpenseEditSession $session, int $index, CategoryId $categoryId): string
    {
        return $this->forSession($session, 'c:' . $index . ':' . $this->encode($categoryId->toUuid()->toBinary()));
    }

    public function storeId(string $action): ?StoreId
    {
        if (!str_starts_with($action, 's:')) {
            return null;
        }

        $binaryId = $this->decode(substr($action, 2));
        if ($binaryId === null) {
            return null;
        }

        try {
            return StoreId::fromString(Uuid::fromBinary($binaryId)->toRfc4122());
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return array{index: int, id: CategoryId}|null */
    public function category(string $action): ?array
    {
        if (preg_match('/^c:(\d+):([A-Za-z0-9_-]{22})$/', $action, $matches) !== 1) {
            return null;
        }
        $binaryId = $this->decode($matches[2]);
        if ($binaryId === null) {
            return null;
        }

        try {
            return ['index' => (int) $matches[1], 'id' => CategoryId::fromString(Uuid::fromBinary($binaryId)->toRfc4122())];
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function encode(string $binaryId): string
    {
        return rtrim(strtr(base64_encode($binaryId), '+/', '-_'), '=');
    }

    private function decode(string $encodedId): ?string
    {
        $binaryId = base64_decode(strtr($encodedId, '-_', '+/'), true);

        return $binaryId !== false && strlen($binaryId) === 16 ? $binaryId : null;
    }
}
