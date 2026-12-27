<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Timeout;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Closes the connection of the database between two HTTP requests of a thread (docs/features/api-runtime/spec.md, R7).
 * In the worker mode of FrankenPHP the services outlive the request, the connection among them; closed, it gives the
 * persistent PDO connection back to the thread, and the next request takes it through {@see TimeoutDriver::connect()}
 * as in the classic mode: the session is reset and a dead connection is replaced before the first statement. A
 * transaction left open ends with the handle (PDO rolls it back), so it holds no lock while the thread waits.
 *
 * Twice: last of the listeners of kernel.terminate, which may still use the connection, and first of the listeners of
 * the next main request, for a request whose exception escaped the kernel without kernel.terminate: its transaction
 * would otherwise take the statements of the next request and roll them back with it. Not `kernel.reset`: a Messenger
 * worker resets the services after every message, and its connection is not persistent. Not in the environments of
 * the tests (`$web` false there), where the connection holds the transaction of DAMA.
 *
 * It takes the connection from the registry (`doctrine`), never the connection itself: the services resetter resets only
 * the services that exist, and it is the registry that clears the entity manager. As a dependency of the first listener
 * of every request the registry always exists, so no request reads the entities that an earlier one left in memory
 * (EntityManagerClearedBetweenRequestsTest).
 */
final readonly class CloseConnectionBetweenRequests implements EventSubscriberInterface
{
    public function __construct(private ManagerRegistry $registry, private bool $web)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', \PHP_INT_MAX],
            KernelEvents::TERMINATE => ['close', \PHP_INT_MIN],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->close();
        }
    }

    public function close(): void
    {
        if (!$this->web) {
            return;
        }

        $connection = $this->registry->getConnection();
        \assert($connection instanceof Connection);
        $connection->close();
    }
}
