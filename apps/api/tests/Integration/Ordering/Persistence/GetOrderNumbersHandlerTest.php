<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Query\GetOrderNumbers;
use App\Ordering\Application\Query\OrderReference;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The numbers of orders by their ids, for the refunds of payments in the panel, through query.bus on shop_test (rolled
 * back after each test).
 */
final class GetOrderNumbersHandlerTest extends KernelTestCase
{
    public function testTheNumbersOfTheKnownOrdersAreGivenByTheirIds(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $first = BackofficeOrderFixture::order($connection, 'paid', '2026-11-05 12:00:00+00:00', '700001');
        $second = BackofficeOrderFixture::order($connection, 'cancelled', '2026-11-05 13:00:00+00:00', '700002');

        $numbers = $this->ask(new GetOrderNumbers([$second, Uuid::v7()->toRfc4122(), 'not-a-uuid', $first, strtoupper($first)]));

        self::assertIsArray($numbers);
        /** @var array<string, OrderReference> $numbers */
        self::assertSame([$second, $first], array_keys($numbers));
        self::assertSame(['700002', '700001'], array_map(static fn (OrderReference $order): string => $order->number, array_values($numbers)));
        self::assertNotSame('', $numbers[$first]->buyerEmail);
    }

    public function testNoIdsAreNoNumbers(): void
    {
        self::assertSame([], $this->ask(new GetOrderNumbers([])));
    }

    public function testMoreThanAPageOfIdsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ask(new GetOrderNumbers(array_map(static fn (): string => Uuid::v7()->toRfc4122(), range(0, GetOrderNumbers::MAX_ORDERS))));
    }

    private function ask(GetOrderNumbers $query): mixed
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus->dispatch($query)->last(HandledStamp::class)?->getResult();
    }
}
