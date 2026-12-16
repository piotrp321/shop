<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * The retention of the audit trail (docs/features/audit-log/spec.md, D4, A7): an entry older than one year is removed in
 * batches until none is left, a younger one stays, and a second run removes nothing.
 */
final class AuditPurgeCommandTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->db = $connection;
    }

    public function testTheEntriesOlderThanAYearAreRemovedInBatchesAndYoungerOnesStay(): void
    {
        $old = [$this->entry('-1 year -1 day'), $this->entry('-1 year -2 days'), $this->entry('-2 years')];
        $young = $this->entry('-1 year +1 day');
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('backoffice:audit-purge'));

        self::assertSame(1, $tester->execute(['--batch-size' => '0']));
        self::assertSame(4, $this->left([...$old, $young]), 'a wrong batch size changes nothing');

        self::assertSame(0, $tester->execute(['--batch-size' => '2']), $tester->getDisplay());
        self::assertStringContainsString('Removed 3 entries.', $tester->getDisplay());
        self::assertSame(1, $this->left([...$old, $young]));
        self::assertSame(1, $this->left([$young]));

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('No entries past the retention.', $tester->getDisplay());
    }

    private function entry(string $ago): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->db->insert('backoffice_audit_entry', [
            'id' => $id,
            'occurred_at' => new \DateTimeImmutable($ago)->format(\DATE_ATOM),
            'actor_type' => 'system',
            'actor_name' => 'system',
            'actor_super_admin' => 'false',
            'resource_type' => 'audit_test',
            'resource_id' => $id,
            'action' => 'created',
        ]);

        return $id;
    }

    /**
     * @param list<string> $ids
     */
    private function left(array $ids): int
    {
        $count = $this->db->fetchOne('SELECT count(*) FROM backoffice_audit_entry WHERE id IN (?)', [$ids], [\Doctrine\DBAL\ArrayParameterType::STRING]);
        \assert(\is_int($count));

        return $count;
    }
}
