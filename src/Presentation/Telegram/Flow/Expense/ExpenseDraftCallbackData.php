<?php

namespace App\Presentation\Telegram\Flow\Expense;

use App\Core\Domain\ValueObject\CategoryId;
use App\Core\Domain\ValueObject\StoreId;
use App\Presentation\Telegram\CallbackActions;
use App\Presentation\Telegram\DTO\TelegramUpdate;
use Symfony\Component\Uid\Uuid;

final readonly class ExpenseDraftCallbackData
{
    /**
     * @return array{token: string, revision: int, action: string}|null
     */
    public function parse(string $callbackData): ?array
    {
        if (
            strlen($callbackData) > 64
            || preg_match('/^exp:t:([a-zA-Z0-9_-]{1,32}):(\d+):(.+)$/D', $callbackData, $matches) !== 1
        ) {
            return null;
        }

        return [
            'token' => $matches[1],
            'revision' => (int) $matches[2],
            'action' => $matches[3],
        ];
    }

    /**
     * @param array{token: string, revision: int, action: string} $callback
     */
    public function matchesDraftSession(array $callback, ExpenseDraftSession $session, TelegramUpdate $update): bool
    {
        $tokenMatches = hash_equals($session->draft->idempotencyKey, $callback['token'])
            || $this->matchesStoreToken($callback, $session)
            || $this->matchesCategoryToken($callback, $session);

        return $tokenMatches
            && $session->interaction->cardRevision === $callback['revision']
            && $session->interaction->cardMessageId === $update->callbackMessageId;
    }

    public function forDraftSession(ExpenseDraftSession $session, string $action): string
    {
        return $this->forValues($session->draft->idempotencyKey, $session->interaction->cardRevision, $action);
    }

    public function forValues(string $token, int $revision, string $action): string
    {
        return CallbackActions::EXPENSE_TOKEN_PREFIX . $token . ':' . $revision . ':' . $action;
    }

    public function forStore(ExpenseDraftSession $draftSession, StoreId $storeId): string
    {
        $encodedStoreId = rtrim(strtr(base64_encode($storeId->toUuid()->toBinary()), '+/', '-_'), '=');
        $action = CallbackActions::EXPENSE_STORE_SELECT_ACTION_PREFIX . $encodedStoreId;
        $token = $this->storeToken($draftSession, $draftSession->interaction->cardRevision, $action);

        return $this->forValues(
            $token,
            $draftSession->interaction->cardRevision,
            $action,
        );
    }

    public function storeIdFromAction(string $action): ?StoreId
    {
        if (!str_starts_with($action, CallbackActions::EXPENSE_STORE_SELECT_ACTION_PREFIX)) {
            return null;
        }

        $encodedStoreId = substr($action, strlen(CallbackActions::EXPENSE_STORE_SELECT_ACTION_PREFIX));
        $binaryStoreId = base64_decode(strtr($encodedStoreId, '-_', '+/'), true);
        if ($binaryStoreId === false || strlen($binaryStoreId) !== 16) {
            return null;
        }

        try {
            return StoreId::fromString(Uuid::fromBinary($binaryStoreId)->toRfc4122());
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function forCategory(ExpenseDraftSession $draftSession, CategoryId $categoryId): string
    {
        $action = CallbackActions::EXPENSE_CATEGORY_SELECT_ACTION_PREFIX . $this->encodeId($categoryId);
        $token = $this->categoryToken($draftSession, $draftSession->interaction->cardRevision, $action);

        return $this->forValues($token, $draftSession->interaction->cardRevision, $action);
    }

    public function categoryIdFromAction(string $action): ?CategoryId
    {
        if (!str_starts_with($action, CallbackActions::EXPENSE_CATEGORY_SELECT_ACTION_PREFIX)) {
            return null;
        }

        $binaryId = $this->decodeId(substr($action, strlen(CallbackActions::EXPENSE_CATEGORY_SELECT_ACTION_PREFIX)));
        if ($binaryId === null) {
            return null;
        }

        try {
            return CategoryId::fromString(Uuid::fromBinary($binaryId)->toRfc4122());
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array{token: string, revision: int, action: string} $callback
     */
    private function matchesStoreToken(array $callback, ExpenseDraftSession $draftSession): bool
    {
        if (!str_starts_with($callback['action'], CallbackActions::EXPENSE_STORE_SELECT_ACTION_PREFIX)) {
            return false;
        }

        return hash_equals(
            $this->storeToken($draftSession, $callback['revision'], $callback['action']),
            $callback['token'],
        );
    }

    private function storeToken(ExpenseDraftSession $draftSession, int $revision, string $action): string
    {
        $maximumTokenLength = 64
            - strlen(CallbackActions::EXPENSE_TOKEN_PREFIX)
            - strlen((string) $revision)
            - strlen($action)
            - 2;
        $tokenLength = min(22, $maximumTokenLength);

        return substr(hash('sha256', $draftSession->draft->idempotencyKey), 0, $tokenLength);
    }

    /**
     * @param array{token: string, revision: int, action: string} $callback
     */
    private function matchesCategoryToken(array $callback, ExpenseDraftSession $draftSession): bool
    {
        if (!str_starts_with($callback['action'], CallbackActions::EXPENSE_CATEGORY_SELECT_ACTION_PREFIX)) {
            return false;
        }

        return hash_equals(
            $this->categoryToken($draftSession, $callback['revision'], $callback['action']),
            $callback['token'],
        );
    }

    private function categoryToken(ExpenseDraftSession $draftSession, int $revision, string $action): string
    {
        $maximumTokenLength = 64
            - strlen(CallbackActions::EXPENSE_TOKEN_PREFIX)
            - strlen((string) $revision)
            - strlen($action)
            - 2;

        return substr(hash('sha256', $draftSession->draft->idempotencyKey), 0, min(22, $maximumTokenLength));
    }

    private function encodeId(CategoryId $categoryId): string
    {
        return rtrim(strtr(base64_encode($categoryId->toUuid()->toBinary()), '+/', '-_'), '=');
    }

    private function decodeId(string $encodedId): ?string
    {
        $binaryId = base64_decode(strtr($encodedId, '-_', '+/'), true);

        return $binaryId !== false && strlen($binaryId) === 16 ? $binaryId : null;
    }
}
