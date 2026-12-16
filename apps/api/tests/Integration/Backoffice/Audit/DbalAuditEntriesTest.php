<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Audit;

use App\Backoffice\Application\Audit\AuditEntryFilter;
use App\Backoffice\Application\Audit\AuditEntryPage;
use App\Backoffice\Application\Audit\ExportAuditEntries;
use App\Backoffice\Application\Audit\InvalidAuditEntryCursor;
use App\Backoffice\Application\Audit\ListAuditEntries;
use App\Backoffice\Infrastructure\Audit\DbalAuditEntries;
use App\Backoffice\Infrastructure\Audit\ExportAuditEntriesHandler;
use App\Backoffice\Infrastructure\Audit\ListAuditEntriesHandler;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The reads of the audit trail (docs/features/audit-log/spec.md, "Odczyt", A6): keyset pages newest first, the filters
 * by the recorded actor and resource, and the first page of each filter on its index without a sort.
 */
final class DbalAuditEntriesTest extends KernelTestCase
{
    private const string ANNA = '6f1d0b8e-2c4a-4e57-9a43-0d6f5e1c2b3a';
    private const string GONE = '0a7c4e21-9b3d-4f86-8e5a-71c2d9f04b6e';

    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->connection->executeStatement('DELETE FROM backoffice_audit_entry');
    }

    public function testThePagesAreNewestFirstAndTheFiltersFindADeletedActorAndResource(): void
    {
        $first = $this->entry('2026-12-01 10:00:00+00:00', self::ANNA, 'promotion', 'p-1', 'created');
        $second = $this->entry('2026-12-02 10:00:00+00:00', self::GONE, 'promotion', 'p-1', 'updated');
        $third = $this->entry('2026-12-02 10:00:00+00:00', self::ANNA, 'promotion', 'p-1', 'deleted');
        $other = $this->entry('2026-12-03 10:00:00+00:00', null, 'import', 'i-1', 'completed');

        $page = $this->list(new ListAuditEntries(new AuditEntryFilter(resourceType: 'promotion', resourceId: 'p-1'), null, 2));
        self::assertNotNull($page->nextCursor);
        $next = $this->list(new ListAuditEntries(new AuditEntryFilter(resourceType: 'promotion', resourceId: 'p-1'), $page->nextCursor, 2));

        // The entries of the same moment follow their ids, newest (the greater v7) first.
        [$later, $earlier] = strcmp($second, $third) > 0 ? [$second, $third] : [$third, $second];
        self::assertSame([$later, $earlier], self::ids($page));
        self::assertEquals(new BoundedCount(3, false), $page->total);
        self::assertSame([$first], self::ids($next));
        self::assertNull($next->nextCursor);
        self::assertNull($next->total);

        self::assertSame([$second], self::ids($this->list(new ListAuditEntries(new AuditEntryFilter(actorId: self::GONE), null))));
        self::assertSame([$other], self::ids($this->list(new ListAuditEntries(new AuditEntryFilter(action: 'completed'), null))));
        self::assertSame([$later, $earlier], self::ids($this->list(new ListAuditEntries(
            new AuditEntryFilter(from: new \DateTimeImmutable('2026-12-02 00:00:00+00:00'), until: new \DateTimeImmutable('2026-12-03 00:00:00+00:00')),
            null,
        ))));
    }

    public function testAnExportReadsOnlyTheEntriesRecordedUpToItsStartPageByPage(): void
    {
        $older = $this->entry('2026-12-01 10:00:00+00:00', self::ANNA, 'promotion', 'p-1', 'created');
        $newer = $this->entry('2026-12-02 10:00:00+00:00', self::ANNA, 'promotion', 'p-1', 'updated');
        $this->entry('2026-12-04 10:00:00+00:00', self::ANNA, 'promotion', 'p-1', 'deleted');
        $handler = new ExportAuditEntriesHandler(new DbalAuditEntries($this->connection, new BoundedCounter($this->connection)));
        $startedAt = new \DateTimeImmutable('2026-12-03 00:00:00+00:00');

        $page = $handler(new ExportAuditEntries(new AuditEntryFilter(), $startedAt, null, 1));
        $last = $handler(new ExportAuditEntries(new AuditEntryFilter(), $startedAt, $page->cursor, 1));
        $end = $handler(new ExportAuditEntries(new AuditEntryFilter(), $startedAt, $last->cursor, 1));

        self::assertSame([$newer], array_map(static fn ($entry): string => $entry->id, $page->items));
        self::assertFalse($page->ended);
        self::assertSame([$older], array_map(static fn ($entry): string => $entry->id, $last->items));
        self::assertSame([], $end->items);
        self::assertTrue($end->ended);
    }

    public function testACursorNobodyIssuedIsRefused(): void
    {
        $this->expectException(InvalidAuditEntryCursor::class);
        $this->list(new ListAuditEntries(new AuditEntryFilter(), 'eyJ0IjoxfQ'));
    }

    /**
     * @return iterable<string, array{AuditEntryFilter, string}>
     */
    public static function filters(): iterable
    {
        yield 'none' => [new AuditEntryFilter(), 'backoffice_audit_entry_time_idx'];
        yield 'the actor' => [new AuditEntryFilter(actorId: self::ANNA), 'backoffice_audit_entry_actor_idx'];
        yield 'the resource' => [new AuditEntryFilter(resourceType: 'promotion', resourceId: 'p-1'), 'backoffice_audit_entry_resource_idx'];
        yield 'the type of the resource' => [new AuditEntryFilter(resourceType: 'promotion'), 'backoffice_audit_entry_time_idx'];
        // A rare action, or one no entry has, would read the whole index of the time (docs/features/audit-log/spec.md, "Indeksy").
        yield 'the action' => [new AuditEntryFilter(action: 'deleted'), 'backoffice_audit_entry_action_idx'];
        yield 'the days' => [new AuditEntryFilter(from: new \DateTimeImmutable('2026-12-01 00:00:00+00:00'), until: new \DateTimeImmutable('2026-12-05 00:00:00+00:00')), 'backoffice_audit_entry_time_idx'];
    }

    #[DataProvider('filters')]
    public function testTheNextPageOfEachFilterReadsItsIndexInItsOrder(AuditEntryFilter $filter, string $index): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->entry('2026-12-0'.($i + 1).' 10:00:00+00:00', self::ANNA, 'promotion', 'p-1', 'deleted');
        }
        // Entries of other actors and resources, so a filter on the actor or the resource is selective.
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO backoffice_audit_entry (id, occurred_at, actor_type, actor_id, actor_name, actor_super_admin, resource_type, resource_id, action)
            SELECT gen_random_uuid(), TIMESTAMPTZ '2026-11-01 00:00:00+00' + n * INTERVAL '1 minute', 'staff', 'other-'||(n % 50), 'Inny', false, 'discount_code', 'c-'||n, 'updated'
            FROM generate_series(1, 5000) AS n
            SQL);
        $this->connection->executeStatement('ANALYZE backoffice_audit_entry');
        $recording = RecordingConnection::like($this->connection);
        $handler = new ListAuditEntriesHandler(new DbalAuditEntries($recording, new BoundedCounter($recording)));

        $cursor = $handler(new ListAuditEntries($filter, null, 1))->nextCursor;
        self::assertNotNull($cursor);
        $handler(new ListAuditEntries($filter, $cursor, 1));
        $plan = $recording->planOfTheLastQuery($this->connection);

        self::assertStringContainsString($index, $plan, $plan);
        self::assertStringNotContainsString('Seq Scan', $plan, $plan);
        self::assertDoesNotMatchRegularExpression('/^\s*(->\s*)?Sort\b/m', $plan, $plan);
    }

    private function list(ListAuditEntries $query): AuditEntryPage
    {
        return new ListAuditEntriesHandler(new DbalAuditEntries($this->connection, new BoundedCounter($this->connection)))($query);
    }

    private function entry(string $at, ?string $actorId, string $resourceType, string $resourceId, string $action): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('backoffice_audit_entry', [
            'id' => $id,
            'occurred_at' => $at,
            'actor_type' => null === $actorId ? 'system' : 'staff',
            'actor_id' => $actorId,
            'actor_name' => null === $actorId ? 'system' : 'anna',
            'actor_super_admin' => 'false',
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'action' => $action,
        ]);

        return $id;
    }

    /**
     * @return list<string>
     */
    private static function ids(AuditEntryPage $page): array
    {
        return array_map(static fn ($entry): string => $entry->id, $page->items);
    }
}
