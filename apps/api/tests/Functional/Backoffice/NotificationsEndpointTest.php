<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Notification\StaffNotification;
use App\Backoffice\Application\Notification\StaffNotifications;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Who sees, counts and marks which notification: a group notification only a member whose role the voter of its
 * subject lets in, an own one only its recipient; marking one they do not see is the 404 of an unknown one.
 */
final class NotificationsEndpointTest extends WebTestCase
{
    private const string OTHER_STAFF = 'b7d1f0b4-6a43-4c8b-9a1e-2f1d0c5e7a11';

    private KernelBrowser $client;
    /** @var array<string, string> type => notification subject */
    private array $subjects = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Other tests commit notifications of their own (forked participants); the counts here are of this test only.
        // The test runs in a transaction that is rolled back, so the deletion stays here.
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $connection->executeStatement('DELETE FROM backoffice_notification');
        $notifications = self::getContainer()->get(StaffNotifications::class);
        \assert($notifications instanceof StaffNotifications);
        $at = new \DateTimeImmutable('-1 hour');
        foreach ([NotificationType::ReviewPending, NotificationType::ReturnRequestSubmitted, NotificationType::RefundRequired] as $type) {
            $notifications->notify(StaffNotification::forStaff($type, $this->subjects[$type->value] = Uuid::v7()->toRfc4122(), $at));
        }
        $notifications->notify(StaffNotification::forMember(NotificationType::ExportFinished, $this->subjects['own'] = Uuid::v7()->toRfc4122(), $at, TestTokenFactory::STAFF_ID, 'orders'));
        $notifications->notify(StaffNotification::forMember(NotificationType::ExportFinished, $this->subjects['other'] = Uuid::v7()->toRfc4122(), $at, self::OTHER_STAFF, 'orders'));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function audiences(): iterable
    {
        yield 'admin' => [['admin'], ['review_pending', 'return_request_submitted', 'refund_required', 'own']];
        yield 'support' => [['support'], ['return_request_submitted', 'refund_required', 'own']];
        yield 'marketing' => [['marketing'], ['review_pending', 'own']];
        yield 'warehouse' => [['warehouse'], ['own']];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $expected keys of the subjects
     */
    #[DataProvider('audiences')]
    public function testAMemberSeesAndCountsOnlyWhatTheirRolesAndOwnershipAllow(array $roles, array $expected): void
    {
        $page = $this->get('/api/v1/admin/notifications?limit=50', $roles);

        $subjects = array_flip($this->subjects);
        $seen = [];
        foreach ($page['items'] as $item) {
            if (isset($subjects[$item['subjectId']])) {
                $seen[] = $subjects[$item['subjectId']];
            }
        }
        self::assertEqualsCanonicalizing($expected, $seen);
        self::assertSame(\count($expected), $page['unread']);
        self::assertSame(\count($expected), $this->get('/api/v1/admin/notifications/unread', $roles)['unread']);
    }

    public function testMarkingANotificationTheMemberDoesNotSeeIsNotFoundAndChangesNothing(): void
    {
        $review = $this->idOf('review_pending', ['admin']);
        $others = $this->idOf('other', ['admin'], self::OTHER_STAFF);

        $this->post("/api/v1/admin/notifications/{$review}/read", ['warehouse']);
        self::assertResponseStatusCodeSame(404);
        $this->post("/api/v1/admin/notifications/{$others}/read", ['admin']);
        self::assertResponseStatusCodeSame(404);

        $this->post("/api/v1/admin/notifications/{$review}/read", ['marketing']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->get('/api/v1/admin/notifications/unread', ['marketing'])['unread']);
        // The read is the member's own: another member still has it unread.
        self::assertSame(4, $this->get('/api/v1/admin/notifications/unread', ['admin'], self::OTHER_STAFF)['unread']);
    }

    public function testMarkAllMarksOnlyWhatTheMemberSees(): void
    {
        $this->post('/api/v1/admin/notifications/read-all', ['support']);
        self::assertResponseStatusCodeSame(204);

        self::assertSame(0, $this->get('/api/v1/admin/notifications/unread', ['support'])['unread']);
        // The same member with another role later still has the review they could not see unread.
        self::assertSame(1, $this->get('/api/v1/admin/notifications/unread', ['marketing'])['unread']);
    }

    public function testPagesFollowTheCursor(): void
    {
        $first = $this->get('/api/v1/admin/notifications?limit=2', ['admin']);
        self::assertCount(2, $first['items']);
        self::assertSame($first['items'][1]['id'], $first['next']);

        $second = $this->get('/api/v1/admin/notifications?limit=2&before='.(string) $first['next'], ['admin']);
        self::assertCount(2, $second['items']);
        self::assertSame([], array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')));
    }

    /**
     * @param list<string> $roles
     *
     * @return array{items: list<array{id: string, subjectId: string}>, unread: int, next: string|null}
     */
    private function get(string $uri, array $roles, string $sub = TestTokenFactory::STAFF_ID): array
    {
        $this->client->request('GET', $uri, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff($roles, ['sub' => $sub])]);
        self::assertResponseStatusCodeSame(200);

        /** @var array{items: list<array{id: string, subjectId: string}>, unread: int, next: string|null} */
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $roles
     */
    private function post(string $uri, array $roles): void
    {
        $this->client->request('POST', $uri, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff($roles)]);
    }

    /**
     * @param list<string> $roles
     */
    private function idOf(string $key, array $roles, string $sub = TestTokenFactory::STAFF_ID): string
    {
        foreach ($this->get('/api/v1/admin/notifications?limit=50', $roles, $sub)['items'] as $item) {
            if ($item['subjectId'] === $this->subjects[$key]) {
                return $item['id'];
            }
        }
        self::fail("No notification {$key}.");
    }
}
