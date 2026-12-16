<?php

declare(strict_types=1);

namespace App\DemoData\Accounts;

use App\DemoData\Copy\CopyWriter;
use App\DemoData\Identity\DemoUuid;
use App\DemoData\Identity\StaffPlan;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\Connection;

/**
 * Step of the generator (docs/features/demo-data/spec.md, "Pracownicy"): the access of the generated staff in the shop,
 * written with COPY: a row of `backoffice_staff_role` for every role of the plan and a row of `backoffice_staff_access`
 * for every staff member with direct permissions. The staff ids are those of the accounts (AccountGenerator::staffId),
 * the role ids are looked up by the name of the default roles of the seed (`backoffice:seed-demo`, which runs before the
 * generator). Every run replaces the rows of the generated staff, found by the version 5 of their ids (UUID v5 of the
 * seed; the accounts of Keycloak and of the seed have random v4 ids), so another seed, count or fingerprint leaves nothing.
 * Each staff member with access gets the entry of the audit trail that a change of access writes
 * (docs/features/audit-log/spec.md), with the actor `system` and the name of the step, at the anchor; its id is the
 * version 5 of the staff id, so a second run replaces it.
 *
 * Tables written: backoffice_staff_role, backoffice_staff_access, backoffice_audit_entry.
 */
final readonly class StaffAccessLoader
{
    private const string GENERATED_ID = '^[0-9a-f]{8}-[0-9a-f]{4}-5';
    /** The names of the audit trail, literally: the generator may not know the Backoffice classes. */
    private const string AUDIT_ACTOR = 'demo-data:staff-access';

    public function __construct(
        private Connection $connection,
        private CopyWriter $copy,
        private PersonDictionaries $people,
    ) {
    }

    /**
     * @return array{roles: int, access: int, audit: int} the rows written
     *
     * @throws \RuntimeException when a default role is missing (the seed has not run)
     */
    public function load(RunContext $context): array
    {
        $accounts = new AccountGenerator($context->namespace, $this->people);

        return $this->connection->transactional(function () use ($accounts, $context): array {
            $ids = $this->roleIds();
            $this->connection->executeStatement('DELETE FROM backoffice_staff_role WHERE staff_id ~ :pattern', ['pattern' => self::GENERATED_ID]);
            $this->connection->executeStatement('DELETE FROM backoffice_staff_access WHERE staff_id ~ :pattern', ['pattern' => self::GENERATED_ID]);
            $this->connection->executeStatement("DELETE FROM backoffice_audit_entry WHERE resource_type = 'staff' AND actor_name = :actor", ['actor' => self::AUDIT_ACTOR]);

            $roles = $this->copy->copy('backoffice_staff_role', ['staff_id', 'role_id'], $this->roleRows($accounts, $context->profile->staff, $ids));
            $access = $this->copy->copy('backoffice_staff_access', ['staff_id', 'permissions', 'version', 'updated_at'], $this->accessRows($accounts, $context->profile->staff, $context->anchor));

            $audit = $this->copy->copy('backoffice_audit_entry', ['id', 'occurred_at', 'actor_type', 'actor_name', 'actor_super_admin', 'resource_type', 'resource_id', 'resource_label', 'action', 'before', 'after'], $this->auditRows($accounts, $context, $ids));

            return ['roles' => $roles, 'access' => $access, 'audit' => $audit];
        });
    }

    /**
     * @return array<string, string> role name => id
     */
    private function roleIds(): array
    {
        /** @var array<string, string> $ids */
        $ids = $this->connection->fetchAllKeyValue('SELECT name, id FROM backoffice_role');
        $missing = array_values(array_diff(StaffPlan::roleNames(), array_keys($ids)));
        if ([] !== $missing) {
            throw new \RuntimeException(\sprintf('The default roles are missing from backoffice_role: %s. Run the seed (backoffice:seed-demo) before the generator.', implode(', ', $missing)));
        }

        return $ids;
    }

    /**
     * @param array<string, string> $ids
     *
     * @return \Generator<list<string>>
     */
    private function roleRows(AccountGenerator $accounts, int $staff, array $ids): \Generator
    {
        for ($number = 1; $number <= $staff; ++$number) {
            foreach ($accounts->staffProfile($number)->roles as $role) {
                yield [$accounts->staffId($number), $ids[$role]];
            }
        }
    }

    /**
     * @return \Generator<list<mixed>>
     */
    private function accessRows(AccountGenerator $accounts, int $staff, \DateTimeImmutable $anchor): \Generator
    {
        for ($number = 1; $number <= $staff; ++$number) {
            $direct = $accounts->staffProfile($number)->direct;
            if ([] !== $direct) {
                yield [$accounts->staffId($number), json_encode($direct, \JSON_THROW_ON_ERROR), 1, $anchor];
            }
        }
    }

    /**
     * @param array<string, string> $ids
     *
     * @return \Generator<list<mixed>>
     */
    private function auditRows(AccountGenerator $accounts, RunContext $context, array $ids): \Generator
    {
        for ($number = 1; $number <= $context->profile->staff; ++$number) {
            $profile = $accounts->staffProfile($number);
            if ([] === $profile->roles && [] === $profile->direct) {
                continue;
            }
            $staffId = $accounts->staffId($number);
            $account = $accounts->staff($number);
            $roles = array_map(static fn (string $role): array => ['id' => $ids[$role], 'name' => $role], $profile->roles);
            yield [
                DemoUuid::v5($context->namespace, 'audit-staff-access-'.$staffId), $context->anchor, 'system', self::AUDIT_ACTOR, 'false',
                'staff', $staffId, trim($account->firstName.' '.$account->lastName), 'access_changed',
                json_encode(['roles' => [], 'permissions' => []], \JSON_THROW_ON_ERROR),
                json_encode(['roles' => $roles, 'permissions' => $profile->direct], \JSON_THROW_ON_ERROR),
            ];
        }
    }
}
