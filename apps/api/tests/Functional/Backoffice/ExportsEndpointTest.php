<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Export\ExportBatch;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Infrastructure\Export\ExportBatchHandler;
use App\Tests\Support\Export\NumbersExportSource;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use AsyncAws\S3\S3Client;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The endpoints of the CSV exports (docs/features/csv-transfer/spec.md, E1, E9, E10, R3, U3) on shop_test (rolled back
 * after each test) and the test bucket of Garage, with the test source NumbersExportSource (any staff member may export
 * it) and the orders (a warehouse worker may not). The batches are handled by the handler as the
 * worker would.
 */
final class ExportsEndpointTest extends WebTestCase
{
    use GrantsStaffAccess;
    private const string PATH = '/api/v1/admin/exports';
    private const string OTHER_STAFF = '9d6f0a51-3c5e-4a8f-9d55-1c3a5b7e2f10';

    private KernelBrowser $client;
    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        NumbersExportSource::reset();
        $this->jobsTransport()->reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $id) {
            $this->s3()->deleteObject(['Bucket' => 'exports-test', 'Key' => $id])->resolve();
        }
        parent::tearDown();
    }

    public function testAStartedExportIsPendingWithItsFiltersAndTheFirstBatchQueued(): void
    {
        $job = $this->start(['count' => '3']);

        self::assertResponseStatusCodeSame(202);
        $this->assertPrivateAndNotStored();
        self::assertSame(NumbersExportSource::TYPE, $job['type']);
        self::assertSame('pending', $job['status']);
        self::assertSame('ewa', $job['staffName']);
        self::assertSame(['count' => '3'], $job['filters']);
        self::assertSame(['Liczba wierszy: 3'], $job['filterLabels']);
        self::assertMatchesRegularExpression('/^liczby-\d{4}-\d{2}-\d{2}-\d{4}\.csv$/', self::text($job['fileName']));
        self::assertNull($job['error']);
        $sent = $this->jobsTransport()->getSent();
        self::assertCount(1, $sent);
        self::assertEquals(new ExportBatch(self::text($job['id']), 0), $sent[0]->getMessage());
    }

    public function testAnUnknownTypeAndAFilterTheListRefusesAre422AtTheirPaths(): void
    {
        $problem = $this->send('POST', self::PATH, ['type' => 'orders-of-mars', 'filters' => []]);
        self::assertSame(422, $problem['status']);
        self::assertSame([['propertyPath' => 'type', 'title' => 'Nie ma takiego rodzaju eksportu.']], $this->violations($problem));

        $problem = $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => ['count' => '1', 'colour' => 'red']]);
        self::assertSame(422, $problem['status']);
        self::assertSame([['propertyPath' => 'filters.colour', 'title' => 'Nieznany filtr.']], $this->violations($problem));

        $problem = $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => ['count' => 'abc']]);
        self::assertSame(422, $problem['status']);
        self::assertSame(['filters.count'], array_column($this->violations($problem), 'propertyPath'));

        $problem = $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => ['count' => 3]]);
        self::assertSame(422, $problem['status']);
        self::assertSame([['propertyPath' => 'filters.count', 'title' => 'Wartość filtra musi być tekstem.']], $this->violations($problem));
        self::assertSame([], $this->jobsTransport()->getSent());
    }

    public function testAFilterNamingNothingIsA404(): void
    {
        $problem = $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => ['count' => '404']]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('Nie ma takiej liczby.', $problem['detail']);
        self::assertSame(0, $this->jobCount());
    }

    public function testAGridTheStaffMemberMayNotExportIsA403(): void
    {
        // The orders: administrators and support only (docs/features/csv-transfer/spec.md, U2).
        $this->send('POST', self::PATH, ['type' => 'orders', 'filters' => []], self::staff([DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(403);
        // Before the validation of the body too.
        $this->send('POST', self::PATH, ['type' => 'orders', 'filters' => 'x'], self::staff([DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(403);

        self::assertSame(0, $this->jobCount());
    }

    public function testTheAuditTrailIsExportedOnlyWithItsPermissionAndExpiresAfterSevenDays(): void
    {
        // docs/features/audit-log/spec.md, D6: the support role sees orders, not the audit trail; its file lives 7 days.
        $this->send('POST', self::PATH, ['type' => 'audit', 'filters' => []], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(403);

        $id = self::text($this->send('POST', self::PATH, ['type' => 'audit', 'filters' => ['resourceType' => 'role']], self::staff([DefaultStaffRoles::ADMINISTRATOR]))['id'] ?? null);
        self::assertResponseStatusCodeSame(202);
        $this->created[] = $id;
        $expiresIn = $this->connection()->fetchOne('SELECT EXTRACT(EPOCH FROM expires_at - created_at) FROM backoffice_export WHERE id = ?', [$id]);
        self::assertIsNumeric($expiresIn);
        self::assertEqualsWithDelta(7 * 86400, (float) $expiresIn, 5);
    }

    public function testTheFourthActiveExportOfAStaffMemberIsA429ButAnotherStaffMemberMayStart(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->start(['count' => '1']);
            self::assertResponseStatusCodeSame(202);
        }

        $problem = $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => ['count' => '1']]);
        self::assertResponseStatusCodeSame(429);
        self::assertSame('Masz już 3 eksporty w toku. Poczekaj, aż któryś się zakończy, albo anuluj go.', $problem['detail']);

        $this->start(['count' => '1'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE], self::OTHER_STAFF));
        self::assertResponseStatusCodeSame(202);
        self::assertSame(4, $this->jobCount());
    }

    public function testWhenTheFilesTakeAllTheirRoomANewExportIsA409(): void
    {
        $id = $this->completed(['count' => '1']);
        $this->connection()->executeStatement('UPDATE backoffice_export SET size = 21474836480 WHERE id = ?', [$id]);

        $problem = $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => ['count' => '1']]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('Brak miejsca na nowe eksporty. Usuń stare pliki eksportów i spróbuj ponownie.', $problem['detail']);
    }

    public function testTheWrittenPartOfAFailedOrCancelledExportDoesNotTakeRoom(): void
    {
        $id = $this->completed(['count' => '1']);
        $this->connection()->executeStatement("UPDATE backoffice_export SET size = 21474836480, status = 'failed' WHERE id = ?", [$id]);
        $other = $this->completed(['count' => '1']);
        $this->connection()->executeStatement("UPDATE backoffice_export SET size = 21474836480, status = 'cancelled' WHERE id = ?", [$other]);

        $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => ['count' => '1']]);

        self::assertResponseStatusCodeSame(202);
    }

    public function testACompletedExportIsDownloadedByASignedAddressAndTheDownloadIsAudited(): void
    {
        $id = $this->completed(['count' => '3']);

        $download = $this->send('POST', self::PATH.'/'.$id.'/download', null, server: ['REMOTE_ADDR' => '203.0.113.7']);

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertIsString($download['url']);
        self::assertStringContainsString('/exports-test/'.$id, $download['url']);
        self::assertStringContainsString('X-Amz-Expires=60', $download['url']);
        $details = $this->send('GET', self::PATH.'/'.$id);
        $export = self::map($details['export'] ?? null);
        self::assertSame('completed', $export['status']);
        self::assertSame(3, $export['rows']);
        // The audit is the administrator's (S5): the author sees the job without it.
        self::assertArrayHasKey('downloads', $details);
        self::assertNull($details['downloads']);
        $downloads = self::map($this->send('GET', self::PATH.'/'.$id, null, self::staff([DefaultStaffRoles::ADMINISTRATOR], self::OTHER_STAFF))['downloads'] ?? null);
        self::assertCount(1, $downloads);
        $download = self::map($downloads[0]);
        self::assertSame('ewa', $download['staffName']);
        self::assertSame('203.0.113.7', $download['clientIp']);
    }

    public function testAnExportNotCompletedCannotBeDownloadedAndARunningOneCannotBeDeleted(): void
    {
        $id = $this->startId(['count' => '3']);

        $this->send('POST', self::PATH.'/'.$id.'/download');
        self::assertResponseStatusCodeSame(409);
        $this->send('DELETE', self::PATH.'/'.$id);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(0, $this->rowCount('SELECT count(*) FROM backoffice_transfer_audit'));
    }

    public function testACancelledExportIsDeletedWithItsAudit(): void
    {
        $id = $this->startId(['count' => '3']);

        $cancelled = $this->send('POST', self::PATH.'/'.$id.'/cancel');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('cancelled', $cancelled['status']);
        $this->send('POST', self::PATH.'/'.$id.'/cancel');
        self::assertResponseStatusCodeSame(409);

        $this->send('DELETE', self::PATH.'/'.$id);
        self::assertResponseStatusCodeSame(204);
        $this->send('GET', self::PATH.'/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheOwnerIsToldOnceOfACancelByAnotherStaffMember(): void
    {
        $id = $this->startId(['count' => '3']);

        $this->send('POST', self::PATH.'/'.$id.'/cancel', null, self::staff([DefaultStaffRoles::ADMINISTRATOR], self::OTHER_STAFF));
        self::assertResponseStatusCodeSame(200);
        $this->send('POST', self::PATH.'/'.$id.'/cancel', null, self::staff([DefaultStaffRoles::ADMINISTRATOR], self::OTHER_STAFF));
        self::assertResponseStatusCodeSame(409);

        $told = $this->connection()->fetchAllAssociative("SELECT recipient_staff_id, label FROM backoffice_notification WHERE type = 'export_cancelled' AND subject_id = ?", [$id]);
        self::assertSame([['recipient_staff_id' => TestTokenFactory::STAFF_ID, 'label' => $this->connection()->fetchOne('SELECT file_name FROM backoffice_export WHERE id = ?', [$id])]], $told, 'the owner is told the outcome and the file');
    }

    public function testACompletedExportIsDeletedWithItsFile(): void
    {
        $id = $this->completed(['count' => '1']);
        $this->send('POST', self::PATH.'/'.$id.'/download');

        $this->send('DELETE', self::PATH.'/'.$id);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->jobCount());
        self::assertSame(0, $this->rowCount('SELECT count(*) FROM backoffice_transfer_audit'));
        self::assertSame([], iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'exports-test', 'Prefix' => $id])->getContents()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function actionsOnAJob(): iterable
    {
        yield 'detail' => ['GET', ''];
        yield 'cancel' => ['POST', '/cancel'];
        yield 'download' => ['POST', '/download'];
        yield 'delete' => ['DELETE', ''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('actionsOnAJob')]
    public function testAJobOfAnotherStaffMemberIsA404AndAnAdministratorSeesIt(string $method, string $suffix): void
    {
        $id = $this->startId(['count' => '1']);

        $problem = $this->send($method, self::PATH.'/'.$id.$suffix, null, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE], self::OTHER_STAFF));
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Nie ma takiego eksportu.', $problem['detail']);

        $this->send('GET', self::PATH.'/'.$id, null, self::staff([DefaultStaffRoles::ADMINISTRATOR], self::OTHER_STAFF));
        self::assertResponseStatusCodeSame(200);
    }

    public function testSeeingTheJobsOfOthersDoesNotLetCancelOrDeleteThem(): void
    {
        $id = $this->completed(['count' => '1']);
        $running = $this->startId(['count' => '2']);
        $viewer = static fn (): string => self::staffWithPermissions([PermissionCatalog::SYSTEM_TRANSFERS_VIEW_ALL], ['sub' => self::OTHER_STAFF, 'preferred_username' => 'jan']);

        $details = $this->send('GET', self::PATH.'/'.$id, null, $viewer());
        self::assertResponseStatusCodeSame(200);
        self::assertFalse(self::map($details['export'] ?? null)['canManage']);
        self::assertSame([false, false], array_column(self::map($this->send('GET', self::PATH, null, $viewer())['items'] ?? null), 'canManage'));
        $this->send('POST', self::PATH.'/'.$id.'/download', null, $viewer());
        self::assertResponseStatusCodeSame(200);

        $problem = $this->send('POST', self::PATH.'/'.$running.'/cancel', null, $viewer());
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Brak dostępu.', $problem['detail']);
        $this->send('DELETE', self::PATH.'/'.$id, null, $viewer());
        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, $this->jobCount());
        self::assertSame('pending', self::map($this->send('GET', self::PATH.'/'.$running)['export'] ?? null)['status']);
        self::assertTrue(self::map($this->send('GET', self::PATH.'/'.$running)['export'] ?? null)['canManage'], 'the author manages their own');

        // The permission to manage does not show a job by itself.
        $this->send('POST', self::PATH.'/'.$running.'/cancel', null, self::staffWithPermissions([PermissionCatalog::SYSTEM_TRANSFERS_MANAGE_ALL], ['sub' => self::OTHER_STAFF]));
        self::assertResponseStatusCodeSame(404);

        $manager = static fn (): string => self::staffWithPermissions([PermissionCatalog::SYSTEM_TRANSFERS_VIEW_ALL, PermissionCatalog::SYSTEM_TRANSFERS_MANAGE_ALL], ['sub' => self::OTHER_STAFF, 'preferred_username' => 'jan']);
        self::assertTrue(self::map($this->send('GET', self::PATH.'/'.$id, null, $manager())['export'] ?? null)['canManage']);
        $this->send('POST', self::PATH.'/'.$running.'/cancel', null, $manager());
        self::assertResponseStatusCodeSame(200);
        $this->send('DELETE', self::PATH.'/'.$id, null, $manager());
        self::assertResponseStatusCodeSame(204);
    }

    public function testAStaffMemberWhoLostThePermissionOfTheGridNoLongerSeesTheirJob(): void
    {
        $id = self::text($this->send('POST', self::PATH, ['type' => 'orders', 'filters' => []], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))['id'] ?? null);
        self::assertResponseStatusCodeSame(202);
        $this->created[] = $id;

        $this->send('GET', self::PATH.'/'.$id, null, self::staff([DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], self::map($this->send('GET', self::PATH, null, self::staff([DefaultStaffRoles::WAREHOUSE]))['items'] ?? null));
        self::assertCount(1, self::map($this->send('GET', self::PATH, null, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))['items'] ?? null));
    }

    public function testTheListShowsTheOwnJobsNewestFirstAndAnAdministratorEveryonesByPages(): void
    {
        $mine = [$this->startId(['count' => '1']), $this->startId(['count' => '2'])];
        $theirs = $this->startId(['count' => '3'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE], self::OTHER_STAFF));

        self::assertSame(array_reverse($mine), $this->ids(self::PATH));

        $admin = self::staff([DefaultStaffRoles::ADMINISTRATOR], 'kc-admin');
        $first = $this->send('GET', self::PATH.'?perPage=2', null, $admin);
        self::assertSame([$theirs, $mine[1]], array_column(self::map($first['items'] ?? null), 'id'));
        $second = $this->send('GET', self::PATH.'?perPage=2&after='.urlencode(self::text($first['nextCursor'] ?? null)), null, $admin);
        self::assertSame([$mine[0]], array_column(self::map($second['items'] ?? null), 'id'));
        self::assertNull($second['nextCursor']);

        $adminsOwn = $this->startId(['count' => '4'], $admin);
        self::assertSame([$adminsOwn], $this->ids(self::PATH.'?author=mine', $admin));
        self::assertSame(array_reverse($mine), $this->ids(self::PATH.'?author=all'), 'only system.transfers.view_all sees others');

        $this->send('GET', self::PATH.'?after=nonsense');
        self::assertResponseStatusCodeSame(400);
        $problem = $this->send('GET', self::PATH.'?author=everyone');
        self::assertResponseStatusCodeSame(400);
        self::assertSame([['propertyPath' => 'author', 'title' => 'Autor może mieć tylko wartość mine albo all.']], $this->violations($problem));
    }

    public function testTheListFiltersByTypeAndStatus(): void
    {
        $pending = $this->startId(['count' => '1']);
        $cancelled = $this->startId(['count' => '2']);
        $this->send('POST', self::PATH.'/'.$cancelled.'/cancel');

        self::assertSame([$cancelled], $this->ids(self::PATH.'?status=cancelled'));
        self::assertSame([$pending], $this->ids(self::PATH.'?status=pending&type='.NumbersExportSource::TYPE));
        self::assertSame([], $this->ids(self::PATH.'?type=orders'), 'only the jobs of the type');

        $problem = $this->send('GET', self::PATH.'?status=validating');
        self::assertResponseStatusCodeSame(400);
        self::assertSame([['propertyPath' => 'status', 'title' => 'Nieznany status.']], $this->violations($problem), 'a status of an import only');
    }

    public function testWithoutAStaffTokenItIs401(): void
    {
        $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => []], TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<mixed>
     */
    private function start(array $filters, ?string $token = null): array
    {
        $job = $this->send('POST', self::PATH, ['type' => NumbersExportSource::TYPE, 'filters' => $filters], $token);
        self::assertIsString($job['id'] ?? null, json_encode($job, \JSON_THROW_ON_ERROR));
        $this->created[] = $job['id'];

        return $job;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function startId(array $filters, ?string $token = null): string
    {
        return self::text($this->start($filters, $token)['id'] ?? null);
    }

    /**
     * @return list<mixed> the ids of the jobs the list gives
     */
    private function ids(string $path, ?string $token = null): array
    {
        return array_column(self::map($this->send('GET', $path, null, $token)['items'] ?? null), 'id');
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private function rowCount(string $sql): int
    {
        $count = $this->connection()->fetchOne($sql);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function completed(array $filters): string
    {
        $id = $this->startId($filters);
        for ($handled = 0; [] !== $sent = $this->jobsTransport()->getSent(); ++$handled) {
            self::assertLessThan(50, $handled);
            $this->jobsTransport()->reset();
            $message = $sent[0]->getMessage();
            \assert($message instanceof ExportBatch);
            ($this->handler())($message);
        }
        self::assertSame('completed', $this->connection()->fetchOne('SELECT status FROM backoffice_export WHERE id = ?', [$id]));

        return $id;
    }

    /**
     * @param array<mixed>|null     $body
     * @param array<string, string> $server
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null, array $server = []): array
    {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.($token ?? self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        if (null !== $body) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $this->client->request($method, $path, server: $server, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();
        $decoded = '' === $content ? [] : json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param list<string> $roles
     */
    private static function staff(array $roles, string $id = TestTokenFactory::STAFF_ID): string
    {
        return self::staffWithRoles($roles, ['sub' => $id, 'preferred_username' => TestTokenFactory::STAFF_ID === $id ? 'ewa' : 'jan']);
    }

    /**
     * @param array<mixed> $problem
     *
     * @return list<array{propertyPath: mixed, title: mixed}>
     */
    private function violations(array $problem): array
    {
        self::assertIsArray($problem['violations'] ?? null);

        return array_values(array_map(static fn (mixed $violation): array => ['propertyPath' => self::map($violation)['propertyPath'] ?? null, 'title' => self::map($violation)['title'] ?? null], $problem['violations']));
    }

    private function assertPrivateAndNotStored(): void
    {
        $directives = array_map(trim(...), explode(',', (string) $this->client->getResponse()->headers->get('Cache-Control')));
        self::assertEqualsCanonicalizing(['private', 'no-store'], $directives);
    }

    private function jobCount(): int
    {
        return $this->rowCount('SELECT count(*) FROM backoffice_export');
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    private function jobsTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.jobs');
        \assert($transport instanceof InMemoryTransport);

        return $transport;
    }

    private function handler(): ExportBatchHandler
    {
        $handler = self::getContainer()->get(ExportBatchHandler::class);
        \assert($handler instanceof ExportBatchHandler);

        return $handler;
    }

    private function s3(): S3Client
    {
        $s3 = self::getContainer()->get('app.s3_client');
        \assert($s3 instanceof S3Client);

        return $s3;
    }
}
