<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Query\ListOrderNotes;
use App\Ordering\Application\View\OrderNoteView;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The internal notes of an order through query.bus on shop_test (rolled back after each test).
 */
final class ListOrderNotesHandlerTest extends KernelTestCase
{
    public function testTheNotesOfTheOrderComeOldestFirstThenByIdAsStored(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $order = BackofficeOrderFixture::order($connection, 'paid', '2026-11-05 12:00:00+00:00', '700001');
        $other = BackofficeOrderFixture::order($connection, 'paid', '2026-11-05 12:00:00+00:00', '700002');
        $insert = 'INSERT INTO ordering_order_note (id, order_id, text, staff_id, staff_username, created_at) VALUES (?, ?, ?, ?, ?, ?)';
        // Stored as an older rule might have left it: not trimmed.
        $connection->executeStatement($insert, ['0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d03', $order, " Druga\nlinia ", 'kc-2', 'ewa', '2026-11-05 14:00:00+00:00']);
        $connection->executeStatement($insert, ['0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d02', $order, 'Pierwsza', 'kc-1', 'anna', '2026-11-05 13:00:00+00:00']);
        $connection->executeStatement($insert, ['0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d01', $order, 'Ta sama chwila', 'kc-1', 'anna', '2026-11-05 14:00:00+00:00']);
        $connection->executeStatement($insert, ['0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d04', $other, 'Inne zamówienie', 'kc-1', 'anna', '2026-11-05 13:00:00+00:00']);

        $notes = $this->ask(new ListOrderNotes($order));

        self::assertEquals([
            new OrderNoteView('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d02', 'Pierwsza', new \DateTimeImmutable('2026-11-05 13:00:00+00:00'), 'kc-1', 'anna'),
            new OrderNoteView('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d01', 'Ta sama chwila', new \DateTimeImmutable('2026-11-05 14:00:00+00:00'), 'kc-1', 'anna'),
            new OrderNoteView('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d03', " Druga\nlinia ", new \DateTimeImmutable('2026-11-05 14:00:00+00:00'), 'kc-2', 'ewa'),
        ], $notes);
    }

    public function testAnUnknownOrderAndAnIdThatIsNoUuidHaveNoNotes(): void
    {
        self::assertSame([], $this->ask(new ListOrderNotes(Uuid::v7()->toRfc4122())));
        self::assertSame([], $this->ask(new ListOrderNotes('not-a-uuid')));
    }

    private function ask(ListOrderNotes $query): mixed
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus->dispatch($query)->last(HandledStamp::class)?->getResult();
    }
}
