<?php

namespace App\Presentation\Telegram\Pagination;

use App\Core\Application\Pagination\PaginationPage;
use App\Presentation\Telegram\Keyboard\InlineKeyboardBuilder;
use InvalidArgumentException;

final readonly class TelegramPaginationKeyboard
{
    /**
     * @template T
     * @param PaginationPage<T> $page
     */
    public function append(
        InlineKeyboardBuilder $keyboard,
        PaginationPage $page,
        string $previousLabel,
        string $previousCallbackPrefix,
        string $nextLabel,
        string $nextCallbackPrefix,
    ): void {
        if ($page->hasPrevious && $previousCallbackPrefix === '') {
            throw new InvalidArgumentException(
                'A Previous callback prefix is required when the page has a previous cursor.',
            );
        }
        if ($page->hasNext && $nextCallbackPrefix === '') {
            throw new InvalidArgumentException('A Next callback prefix is required when the page has a next cursor.');
        }
        if (!$page->hasPrevious && !$page->hasNext) {
            return;
        }

        $keyboard->row();
        if ($page->hasPrevious) {
            $keyboard->button($previousLabel, $this->callbackData($previousCallbackPrefix, $page->previousCursor));
        }
        if ($page->hasNext) {
            $keyboard->button($nextLabel, $this->callbackData($nextCallbackPrefix, $page->nextCursor));
        }
        $keyboard->row();
    }

    private function callbackData(string $prefix, ?string $cursor): string
    {
        if ($cursor === null) {
            throw new InvalidArgumentException('A pagination cursor is required for a navigation button.');
        }

        $callbackData = $prefix . $cursor;
        if (strlen($callbackData) > 64) {
            throw new InvalidArgumentException('Telegram pagination callback data cannot exceed 64 bytes.');
        }

        return $callbackData;
    }
}
