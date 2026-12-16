<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Audit;

use App\Backoffice\Infrastructure\Audit\AuditContext;
use App\Backoffice\Infrastructure\Audit\DbalAuditTrail;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditResource;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Infrastructure\Observability\CorrelationId;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/**
 * The entry is written in the transaction of its operation (docs/features/audit-log/spec.md, A1): a rolled-back
 * operation leaves none, an entry outside a transaction is refused, and only the changed fields are kept, a customer's
 * personal data as a marker.
 */
final class DbalAuditTrailTest extends KernelTestCase
{
    private Connection $connection;
    private AuditTrail $audit;
    private AuditResource $resource;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $audit = self::getContainer()->get(AuditTrail::class);
        \assert($audit instanceof AuditTrail);
        $this->audit = $audit;
        $this->resource = new AuditResource('audit_test', ['name', 'discount', 'email'], ['email']);
    }

    public function testARolledBackOperationLeavesNoEntry(): void
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->beginTransaction();
        $this->audit->record(AuditChange::created($this->resource, $id, 'Test', ['name' => 'Test', 'discount' => 90]));
        $this->connection->rollBack();

        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM backoffice_audit_entry WHERE resource_id = ?', [$id]));
    }

    public function testAnUpdateKeepsTheChangedFieldsAndOnlyAMarkerOfPersonalData(): void
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->transactional(fn () => $this->audit->record(AuditChange::updated($this->resource, $id, 'Test',
            ['name' => 'Test', 'discount' => 90, 'email' => 'jan@example.com'],
            ['name' => 'Test', 'discount' => 10, 'email' => 'anna@example.com'],
        )));

        self::assertSame(
            ['actor_type' => 'system', 'actor_id' => null, 'before' => '{"email": {"changed": true}, "discount": 90}', 'after' => '{"email": {"changed": true}, "discount": 10}'],
            $this->connection->fetchAssociative('SELECT actor_type, actor_id, before::text AS before, after::text AS after FROM backoffice_audit_entry WHERE resource_id = ?', [$id]),
        );
    }

    public function testAFieldOutsideTheListOfTheResourceIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        AuditChange::created($this->resource, Uuid::v7()->toRfc4122(), null, ['password' => 'x']);
    }

    public function testAnEntryOutsideATransactionIsRefused(): void
    {
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->connection->getParams();
        $outside = new DbalAuditTrail(DriverManager::getConnection($params, new DbalConfiguration()), new AuditContext(), new CorrelationId(), new MockClock());

        $this->expectException(\LogicException::class);
        $outside->record(AuditChange::created($this->resource, Uuid::v7()->toRfc4122(), null, ['name' => 'Test']));
    }
}
