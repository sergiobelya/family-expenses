<?php

namespace App\Core\Infrastructure\Outbox;

use App\Core\Application\Messenger\CommandFenceValidatorInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

final readonly class CommandFenceMiddleware implements MiddlewareInterface
{
    public function __construct(private CommandFenceValidatorInterface $validator) {}

    #[\Override]
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $stamp = $envelope->last(CommandFenceStamp::class);
        if ($stamp !== null) {
            $this->validator->assertCurrent($stamp->fence);
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
