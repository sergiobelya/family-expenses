<?php

namespace App\Presentation\Telegram\Infrastructure\Persistence\Doctrine;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Core\Application\Messenger\CommandFenceValidatorInterface;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;

final readonly class DoctrineTelegramChatFenceValidator implements CommandFenceValidatorInterface
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function assertCurrent(CommandFence $fence): void
    {
        if ($fence->resourceType !== CommandFence::TELEGRAM_PRIVATE_CHAT) {
            throw CommandFenceRejectedException::stale();
        }
        if ($fence->deadlineAt <= $this->clock->now()->getTimestamp()) {
            throw CommandFenceRejectedException::stale();
        }
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Telegram command fences must be validated inside the command transaction.');
        }

        $token = $this->connection->fetchOne(
            'SELECT token FROM telegram_chat_fence WHERE chat_id = :chat_id FOR SHARE',
            ['chat_id' => $fence->resourceId],
        );
        if ($token === false || (int) $token !== $fence->token) {
            throw CommandFenceRejectedException::stale();
        }
    }
}
