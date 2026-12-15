<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The tiles of the order list (GET /api/v1/admin/orders/queues): each count with the filter of its list, null for a role
 * that does not see that list, and kept for a while (docs/features/order-management/spec.md, „Stan płatności, kolejki
 * i skutki operacji”). On shop_test, rolled back after each test.
 */
final class OrderQueuesEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait {
        setUp as setUpClient;
    }

    private const string PATH = '/api/v1/admin/orders/queues';

    protected function setUp(): void
    {
        $this->setUpClient();
        BackofficeOrderFixture::noOrders($this->connection);
        $this->connection->executeStatement('DELETE FROM ordering_return_request');
    }

    /**
     * @return iterable<string, array{list<string>, array<string, ?array{value: int, capped: bool}>}>
     */
    public static function roles(): iterable
    {
        $count = static fn (int $value): array => ['value' => $value, 'capped' => false];
        $all = ['paidToShip' => $count(2), 'awaitingPayment' => $count(1), 'pendingRefunds' => $count(2), 'overdueRefunds' => $count(1), 'returnRequests' => $count(3), 'overdueComplaints' => $count(1)];

        yield 'admin' => [[DefaultStaffRoles::ADMINISTRATOR], $all];
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE], $all];
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE], ['paidToShip' => $count(2), 'awaitingPayment' => null, 'pendingRefunds' => null, 'overdueRefunds' => null, 'returnRequests' => $count(3), 'overdueComplaints' => $count(1)]];
    }

    /**
     * @param list<string>                                    $roles
     * @param array<string, ?array{value: int, capped: bool}> $expected
     */
    #[DataProvider('roles')]
    public function testEveryRoleSeesTheCountsOfTheListsItSeesAndNullForTheOthers(array $roles, array $expected): void
    {
        $this->seed();

        $body = $this->getJson(self::PATH, self::staff($roles));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('OrderQueues', $body);
        self::assertSame($expected + ['limit' => 1000], $body);
    }

    public function testMarketingIsForbiddenAndATokenIsRequired(): void
    {
        $this->assertProblem(403, $this->getJson(self::PATH, self::staff([DefaultStaffRoles::MARKETING])));
        $this->assertUnauthorized($this->getJson(self::PATH, null));
        $this->assertUnauthorized($this->getJson(self::PATH, TestTokenFactory::customer()));
    }

    private function seed(): void
    {
        BackofficeOrderFixture::order($this->connection, 'paid', '-2 days', 'R-100001');
        BackofficeOrderFixture::order($this->connection, 'paid', '-1 day', 'R-100002');
        BackofficeOrderFixture::order($this->connection, 'new', '-1 hour', 'R-100003');
        BackofficeOrderFixture::order($this->connection, 'returned', '-20 days', 'R-100004', refundDueAt: self::at('-2 days'));
        $delivered = BackofficeOrderFixture::order($this->connection, 'cancelled_by_staff', '-3 days', 'R-100005', refundDueAt: self::at('+5 days'));
        // Waiting: a withdrawal, a complaint past the term of its answer (14 days after the day of the submission) and
        // one within it; a rejected withdrawal is in no queue.
        foreach ([['submitted', 'withdrawal', '-1 hour'], ['rejected', 'withdrawal', '-1 hour'], ['submitted', 'complaint', '-30 days'], ['submitted', 'complaint', '-13 days']] as $sequence => [$status, $kind, $submittedAt]) {
            $id = Uuid::v7()->toRfc4122();
            $rejected = 'rejected' === $status;
            $complaint = 'complaint' === $kind;
            $this->connection->insert('ordering_return_request', [
                'id' => $id,
                'order_id' => $delivered,
                'sequence' => $sequence + 1,
                'kind' => $kind,
                'reason' => $complaint ? 'damaged' : null,
                'description' => $complaint ? 'Ekran pękł po tygodniu' : null,
                'lines' => json_encode([['variantId' => Uuid::v7()->toRfc4122(), 'quantity' => 1]], \JSON_THROW_ON_ERROR),
                'submitted_at' => self::at($submittedAt),
                'idempotency_key' => 'key-'.$id,
                'request_fingerprint' => str_repeat('a', 64),
                'status' => $status,
                'decided_at' => $rejected ? self::at('-30 minutes') : null,
                'decided_by_staff_id' => $rejected ? 'kc-staff-1' : null,
                'decided_by_username' => $rejected ? 'anna' : null,
                'rejection_reason' => $rejected ? 'Po terminie.' : null,
            ]);
        }
    }

    private static function at(string $relative): string
    {
        return new \DateTimeImmutable($relative)->format('Y-m-d H:i:sP');
    }
}
