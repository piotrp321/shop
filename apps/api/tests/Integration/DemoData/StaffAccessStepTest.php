<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Accounts\AccountGenerator;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Profile\RunContextFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;

/**
 * The staff access step (demo-data:staff-access) with the profile small, on shop_test in the transaction of the test:
 * the roles of the plan are looked up by name, the direct permissions are written, a run replaces the rows of the generated
 * staff only, and a missing default role stops the step.
 */
final class StaffAccessStepTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    /** The default roles of the seed, literally (the generator may not know the Backoffice classes), with fixed ids. */
    private const array ROLES = [
        '0193b5a0-0000-7000-8000-000000000001' => 'Administrator',
        '0193b5a0-0000-7000-8000-000000000002' => 'Obsługa klienta',
        '0193b5a0-0000-7000-8000-000000000003' => 'Magazyn',
        '0193b5a0-0000-7000-8000-000000000004' => 'Marketing',
        '0193b5a0-0000-7000-8000-000000000005' => 'Zarząd',
        '0193b5a0-0000-7000-8000-000000000006' => 'Finanse',
        '0193b5a0-0000-7000-8000-000000000007' => 'Redaktor katalogu',
    ];
    private const string FOREIGN_STAFF = '00000000-0000-4000-8000-0000000000aa';

    protected function setUp(): void
    {
        foreach (['backoffice_staff_role', 'backoffice_staff_access', 'backoffice_audit_entry'] as $table) {
            self::assertSame(0, $this->int($this->connection()->fetchOne('SELECT count(*) FROM '.$table)), 'shop_test has rows in '.$table.' that are not the ones of this test.');
        }
    }

    #[Group('demo-data-smoke')]
    public function testTheRolesAndDirectPermissionsOfThePlanAreWrittenAndARunReplacesOnlyTheGeneratedRows(): void
    {
        $connection = $this->connection();
        $this->seedRoles($connection);
        $connection->executeStatement('INSERT INTO backoffice_staff_role (staff_id, role_id) VALUES (?, ?)', [self::FOREIGN_STAFF, '0193b5a0-0000-7000-8000-000000000003']);
        // A row left by a run of another seed.
        $connection->executeStatement('INSERT INTO backoffice_staff_role (staff_id, role_id) VALUES (?, ?)', ['6ba7b810-9dad-51d1-80b4-00c04fd430c8', '0193b5a0-0000-7000-8000-000000000003']);

        $this->succeeds('demo-data:staff-access');
        $first = $connection->fetchAllAssociative('SELECT staff_id, role_id FROM backoffice_staff_role ORDER BY staff_id, role_id');
        $firstAudit = $connection->fetchAllAssociative('SELECT id, resource_id, after FROM backoffice_audit_entry ORDER BY id');
        $this->succeeds('demo-data:staff-access');
        self::assertSame($firstAudit, $connection->fetchAllAssociative('SELECT id, resource_id, after FROM backoffice_audit_entry ORDER BY id'), 'a second run replaces the entries');

        self::assertSame($first, $connection->fetchAllAssociative('SELECT staff_id, role_id FROM backoffice_staff_role ORDER BY staff_id, role_id'), 'a second run changes nothing');
        self::assertSame(1, $this->int($connection->fetchOne('SELECT count(*) FROM backoffice_staff_role WHERE staff_id = ?', [self::FOREIGN_STAFF])), 'a foreign row stays');
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM backoffice_staff_role WHERE staff_id = '6ba7b810-9dad-51d1-80b4-00c04fd430c8'")));

        $factory = self::getContainer()->get(RunContextFactory::class);
        $people = self::getContainer()->get(PersonDictionaries::class);
        self::assertInstanceOf(RunContextFactory::class, $factory);
        self::assertInstanceOf(PersonDictionaries::class, $people);
        $context = $factory->create('small', null, null, self::ANCHOR);
        $accounts = new AccountGenerator($context->namespace, $people);
        $expectedRoles = $expectedDirect = $expectedAudit = 0;
        foreach (range(1, $context->profile->staff) as $number) {
            $profile = $accounts->staffProfile($number);
            $names = $connection->fetchFirstColumn('SELECT r.name FROM backoffice_staff_role s JOIN backoffice_role r ON r.id = s.role_id WHERE s.staff_id = ?', [$accounts->staffId($number)]);
            self::assertEqualsCanonicalizing($profile->roles, $names, 'roles of '.$number);
            $direct = $connection->fetchOne('SELECT permissions FROM backoffice_staff_access WHERE staff_id = ?', [$accounts->staffId($number)]);
            self::assertSame($profile->direct, false === $direct ? [] : json_decode($this->text($direct), true), 'direct permissions of '.$number);
            $expectedRoles += \count($profile->roles);
            $expectedDirect += [] === $profile->direct ? 0 : 1;
            $after = $connection->fetchOne("SELECT after FROM backoffice_audit_entry WHERE resource_type = 'staff' AND action = 'access_changed' AND actor_type = 'system' AND resource_id = ?", [$accounts->staffId($number)]);
            if ([] === $profile->roles && [] === $profile->direct) {
                self::assertFalse($after, 'no entry without access: '.$number);
                continue;
            }
            ++$expectedAudit;
            $access = json_decode($this->text($after), true);
            self::assertIsArray($access);
            self::assertEqualsCanonicalizing($profile->roles, array_column(\is_array($access['roles'] ?? null) ? $access['roles'] : [], 'name'), 'audit roles of '.$number);
        }
        self::assertSame($expectedAudit, $this->int($connection->fetchOne('SELECT count(*) FROM backoffice_audit_entry')));
        self::assertSame($expectedRoles + 1, $this->int($connection->fetchOne('SELECT count(*) FROM backoffice_staff_role')));
        self::assertSame($expectedDirect, $this->int($connection->fetchOne('SELECT count(*) FROM backoffice_staff_access')));
    }

    public function testAMissingDefaultRoleStopsTheStepAndWritesNothing(): void
    {
        $connection = $this->connection();
        $this->seedRoles($connection);
        $connection->executeStatement('DELETE FROM backoffice_role WHERE name = ?', ['Finanse']);

        $tester = $this->step('demo-data:staff-access');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Finanse', $tester->getDisplay());
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM backoffice_staff_role')));
    }

    private function seedRoles(Connection $connection): void
    {
        foreach (self::ROLES as $id => $name) {
            $connection->executeStatement(
                "INSERT INTO backoffice_role (id, name, description, permissions, version, created_at, updated_at) VALUES (?, ?, '', '[]', 1, now(), now()) ON CONFLICT DO NOTHING",
                [$id, $name],
            );
        }
    }
}
