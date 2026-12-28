<?php

namespace App\Tests\Unit\Core\Infrastructure\Outbox;

use App\Core\Application\Messenger\CommandFence;
use App\Core\Application\Messenger\CommandFenceRejectedException;
use App\Core\Application\Messenger\CommandFenceValidatorInterface;
use App\Core\Infrastructure\Outbox\CommandFenceMiddleware;
use App\Core\Infrastructure\Outbox\CommandFenceStamp;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

final class CommandFenceMiddlewareTest extends TestCase
{
    public function testValidatesFenceBeforeDispatchingTheSynchronousCommand(): void
    {
        $fence = new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, 111, 7, PHP_INT_MAX);
        $envelope = Envelope::wrap(new stdClass())->with(new CommandFenceStamp($fence));
        $validator = $this->createMock(CommandFenceValidatorInterface::class);
        $validator->expects(self::once())->method('assertCurrent')->with($fence);
        $nextMiddleware = $this->createMock(MiddlewareInterface::class);
        $nextMiddleware->expects(self::once())->method('handle')->with($envelope, self::anything())->willReturn($envelope);
        $stack = $this->createMock(StackInterface::class);
        $stack->expects(self::once())->method('next')->willReturn($nextMiddleware);

        self::assertSame($envelope, (new CommandFenceMiddleware($validator))->handle($envelope, $stack));
    }

    public function testStaleFencePreventsCommandHandlerExecution(): void
    {
        $fence = new CommandFence(CommandFence::TELEGRAM_PRIVATE_CHAT, 111, 6, PHP_INT_MAX);
        $envelope = Envelope::wrap(new stdClass())->with(new CommandFenceStamp($fence));
        $validator = $this->createMock(CommandFenceValidatorInterface::class);
        $validator->expects(self::once())
            ->method('assertCurrent')
            ->with($fence)
            ->willThrowException(CommandFenceRejectedException::stale());
        $stack = $this->createMock(StackInterface::class);
        $stack->expects(self::never())->method('next');

        $this->expectException(CommandFenceRejectedException::class);
        (new CommandFenceMiddleware($validator))->handle($envelope, $stack);
    }

    public function testUnfencedCommandDoesNotQueryTheValidator(): void
    {
        $envelope = Envelope::wrap(new stdClass());
        $validator = $this->createMock(CommandFenceValidatorInterface::class);
        $validator->expects(self::never())->method('assertCurrent');
        $nextMiddleware = $this->createMock(MiddlewareInterface::class);
        $nextMiddleware->expects(self::once())->method('handle')->with($envelope, self::anything())->willReturn($envelope);
        $stack = $this->createMock(StackInterface::class);
        $stack->expects(self::once())->method('next')->willReturn($nextMiddleware);

        self::assertSame($envelope, (new CommandFenceMiddleware($validator))->handle($envelope, $stack));
    }
}
