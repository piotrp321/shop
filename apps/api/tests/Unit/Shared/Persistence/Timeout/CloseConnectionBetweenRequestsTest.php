<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Persistence\Timeout;

use App\Shared\Infrastructure\Persistence\Timeout\CloseConnectionBetweenRequests;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The worker mode of FrankenPHP (docs/features/api-runtime/spec.md, R7): the connection of a web request is closed when
 * the request ends and again before the next main request starts, so a transaction that a request leaves on it (also
 * when an exception escapes the kernel and kernel.terminate never comes) does not take the statements of the next one.
 */
final class CloseConnectionBetweenRequestsTest extends TestCase
{
    public function testAWebConnectionIsClosedAtTheStartOfAMainRequestAndAtTheEndOfTheRequest(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('close');
        $dispatcher = $this->dispatcher($connection, true);

        $dispatcher->dispatch($this->requestEvent(HttpKernelInterface::MAIN_REQUEST), KernelEvents::REQUEST);
        $dispatcher->dispatch($this->terminateEvent(), KernelEvents::TERMINATE);
    }

    public function testASubRequestKeepsTheConnectionOfItsMainRequest(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('close');

        $this->dispatcher($connection, true)->dispatch($this->requestEvent(HttpKernelInterface::SUB_REQUEST), KernelEvents::REQUEST);
    }

    public function testOutsideAWebRequestTheConnectionIsLeftOpen(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('close');
        $dispatcher = $this->dispatcher($connection, false);

        $dispatcher->dispatch($this->requestEvent(HttpKernelInterface::MAIN_REQUEST), KernelEvents::REQUEST);
        $dispatcher->dispatch($this->terminateEvent(), KernelEvents::TERMINATE);
    }

    public function testItRunsBeforeEveryOtherListenerOfTheRequestAndAfterEveryOtherOfTheTermination(): void
    {
        $events = CloseConnectionBetweenRequests::getSubscribedEvents();

        self::assertSame(\PHP_INT_MAX, $events[KernelEvents::REQUEST][1]);
        self::assertSame(\PHP_INT_MIN, $events[KernelEvents::TERMINATE][1]);
    }

    private function dispatcher(Connection $connection, bool $web): EventDispatcher
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($connection);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new CloseConnectionBetweenRequests($registry, $web));

        return $dispatcher;
    }

    private function requestEvent(int $type): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(), $type);
    }

    private function terminateEvent(): TerminateEvent
    {
        return new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response());
    }
}
