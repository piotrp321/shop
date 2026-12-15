<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * POST /api/v1/admin/orders/{orderId}/notes on PostgreSQL (shop_test, rolled back after each test)
 * (docs/features/admin-tools/spec.md, N1–N5): a note of a staff member who sees orders, outside the aggregate, so the
 * version of the order stays; the detail of the order has it in its timeline.
 */
final class AddOrderNoteEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;

    private const string UNKNOWN_ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000ff';
    private const string LIMIT = 'tag:piotrp321.github.io,2026:shop/problems/order-note-limit';

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function staffWhoSeeOrders(): iterable
    {
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('staffWhoSeeOrders')]
    public function testANoteIsAddedToTheTimelineWithTheStaffMemberAndTheVersionStays(array $roles): void
    {
        [$orderId] = $this->paidOrder();
        $before = new \DateTimeImmutable('-1 second');

        $order = $this->postJson($this->path($orderId), ['text' => "  Klient dzwonił.\nProsi o dostawę po 16.  "], self::staff($roles, 'ewa'));

        self::assertResponseStatusCodeSame(201);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame(2, $order['version'], 'a note is no change of the order');
        self::assertIsArray($order['timeline']);
        self::assertSame(['status', 'status', 'note'], array_column($order['timeline'], 'type'));
        $note = $order['timeline'][2];
        self::assertIsArray($note);
        self::assertSame("Klient dzwonił.\nProsi o dostawę po 16.", $note['text']);
        self::assertSame('ewa', $note['staffUsername']);
        self::assertIsString($note['staffId']);
        self::assertIsString($note['noteId']);
        self::assertIsString($note['occurredAt']);
        self::assertStringEndsWith('+00:00', $note['occurredAt']);
        self::assertGreaterThanOrEqual($before, new \DateTimeImmutable($note['occurredAt']));
        self::assertSame(2, $this->scalarInt('SELECT version FROM ordering_order WHERE id = ?', [$orderId]));

        $detail = $this->getJson('/api/v1/admin/orders/'.$orderId, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertSame($order['timeline'], $detail['timeline']);
        self::assertCount(2, \is_array($detail['history']) ? $detail['history'] : [], 'the history keeps only the changes of the status');
    }

    public function testTheNotesFollowEachOtherInTheOrderTheyWereAdded(): void
    {
        [$orderId] = $this->paidOrder();

        $this->postJson($this->path($orderId), ['text' => 'Pierwsza'], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        $order = $this->postJson($this->path($orderId), ['text' => 'Druga'], self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertIsArray($order['timeline']);
        $notes = array_values(array_filter($order['timeline'], static fn (mixed $entry): bool => \is_array($entry) && 'note' === $entry['type']));
        self::assertSame(['Pierwsza', 'Druga'], array_column($notes, 'text'));
    }

    public function testThe501stNoteIsA409AndNothingIsAdded(): void
    {
        [$orderId] = $this->paidOrder();
        $this->connection->executeStatement(
            "INSERT INTO ordering_order_note (id, order_id, text, staff_id, staff_username, created_at)
             SELECT gen_random_uuid(), ?, 'Notatka ' || n, 'kc-1', 'anna', now() - interval '1 hour' + n * interval '1 second' FROM generate_series(1, 500) n",
            [$orderId],
        );

        $problem = $this->postJson($this->path($orderId), ['text' => 'Jedna za dużo'], self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        $this->assertConflict(self::LIMIT, 'Zamówienie ma już 500 notatek, więcej nie można dodać.', $problem);
        self::assertSame(500, $this->scalarInt('SELECT count(*) FROM ordering_order_note WHERE order_id = ?', [$orderId]));
    }

    public function testAnUnknownOrderAndAnIdThatIsNoUuidAreA404(): void
    {
        $this->assertProblem(404, $this->postJson($this->path(self::UNKNOWN_ORDER), ['text' => 'Notatka'], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        $this->assertProblem(404, $this->postJson('/api/v1/admin/orders/'.Uuid::v4()->toRfc4122().'x/notes', ['text' => 'Notatka'], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'no text' => [[], 'To pole jest wymagane.'];
        yield 'null' => [['text' => null], 'Notatka jest wymagana.'];
        yield 'too long' => [['text' => str_repeat('a', 2001)], 'Notatka może mieć najwyżej 2000 znaków.'];
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidTextIsA422AtTheTextAndAddsNothing(array $body, string $message): void
    {
        [$orderId] = $this->paidOrder();

        $problem = $this->postJson($this->path($orderId), $body, self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame(['text'], $this->violationPaths(422, $problem));
        self::assertIsArray($problem['violations']);
        self::assertSame([$message], array_column($problem['violations'], 'title'));
        self::assertSame(0, $this->scalarInt('SELECT count(*) FROM ordering_order_note'));
    }

    public function testMarketingAloneMayNotAddANoteEvenToAnUnknownOrderOrWithABadBody(): void
    {
        [$orderId] = $this->paidOrder();

        $this->assertProblem(403, $this->postJson($this->path($orderId), ['text' => 'Notatka'], self::staff([DefaultStaffRoles::MARKETING])));
        $this->assertProblem(403, $this->postJson($this->path(self::UNKNOWN_ORDER), ['text' => 'Notatka'], self::staff([DefaultStaffRoles::MARKETING])));
        $this->assertProblem(403, $this->postJson($this->path($orderId), '{not json', self::staff([DefaultStaffRoles::MARKETING])));
    }

    public function testWithoutATokenItIsA401AndABodyThatIsNoJsonA400(): void
    {
        [$orderId] = $this->paidOrder();

        $this->assertUnauthorized($this->postJson($this->path($orderId), ['text' => 'Notatka'], null));
        $this->assertProblem(400, $this->postJson($this->path($orderId), '{"text": "a"', self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        $this->assertProblem(415, $this->postJson($this->path($orderId), 'text=a', self::staff([DefaultStaffRoles::ADMINISTRATOR]), 'text/plain'));
    }

    private function path(string $orderId): string
    {
        return '/api/v1/admin/orders/'.$orderId.'/notes';
    }
}
