<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Messaging;

use App\Catalog\Application\Query\GetBackofficeCategory;
use App\Catalog\Domain\Category\CategoryNotFound;
use App\Tests\Support\TestMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The application gets the exception of the handler from a dispatch (`unwrap_exceptions` of the buses); a message
 * received by a worker still fails with HandlerFailedException, which its retries and `failed` rely on.
 */
final class UnwrappedHandlerExceptionTest extends KernelTestCase
{
    public function testACommandDispatchedByTheApplicationThrowsTheExceptionOfItsHandler(): void
    {
        try {
            $this->bus('command.bus')->dispatch(new TestMessage('other'));
            self::fail('The handler did not fail.');
        } catch (\Throwable $failure) {
            // The handler throws a plain \RuntimeException; HandlerFailedException extends it, so the class is compared.
            self::assertSame(\RuntimeException::class, $failure::class);
            self::assertSame('internal secret', $failure->getMessage());
        }
    }

    public function testAQueryDispatchedByTheApplicationThrowsTheExceptionOfItsHandler(): void
    {
        try {
            $this->bus('query.bus')->dispatch(new GetBackofficeCategory(Uuid::v7()->toRfc4122()));
            self::fail('The handler did not fail.');
        } catch (\Throwable $failure) {
            self::assertSame(CategoryNotFound::class, $failure::class);
        }
    }

    public function testAReceivedMessageStillFailsWithHandlerFailedException(): void
    {
        try {
            $this->bus('command.bus')->dispatch(new TestMessage('other'), [new ReceivedStamp('scheduled')]);
            self::fail('The handler did not fail.');
        } catch (HandlerFailedException $failure) {
            self::assertInstanceOf(\RuntimeException::class, $failure->getPrevious());
            self::assertSame('internal secret', $failure->getPrevious()->getMessage());
        }
    }

    private function bus(string $id): MessageBusInterface
    {
        $bus = self::getContainer()->get($id);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }
}
