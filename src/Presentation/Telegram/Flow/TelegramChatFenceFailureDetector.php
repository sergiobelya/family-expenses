<?php

namespace App\Presentation\Telegram\Flow;

use App\Core\Application\Messenger\CommandFenceRejectedException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

final readonly class TelegramChatFenceFailureDetector
{
    public static function contains(Throwable $exception): bool
    {
        if ($exception instanceof CommandFenceRejectedException) {
            return true;
        }

        if ($exception instanceof HandlerFailedException) {
            foreach ($exception->getWrappedExceptions() as $wrappedException) {
                if (self::contains($wrappedException)) {
                    return true;
                }
            }
        }

        $previous = $exception->getPrevious();

        return $previous !== null && $previous !== $exception && self::contains($previous);
    }
}
