<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Domain\Exception\NotFound;
use App\Shared\Domain\Exception\Unavailable;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Throws what the message asks for, to test how failures from a sync bus handler become responses.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class TestMessageHandler
{
    public function __construct(private MessageBusInterface $commandBus)
    {
    }

    public function __invoke(TestMessage $message): void
    {
        if (str_starts_with($message->failure, 'nested-')) {
            // The inner dispatch throws the failure of its handler, and the bus of this handler passes it on.
            $this->commandBus->dispatch(new TestMessage(substr($message->failure, \strlen('nested-'))));
        }

        throw match ($message->failure) {
            'project' => new class('Category not found.') extends \RuntimeException implements NotFound {},
            'framework' => new BadRequestHttpException('internal secret'),
            'unavailable' => new class('The provider is down.') extends \RuntimeException implements Unavailable {},
            'authentication' => new AuthenticationException('secret detail'),
            default => new \RuntimeException('internal secret'),
        };
    }
}
