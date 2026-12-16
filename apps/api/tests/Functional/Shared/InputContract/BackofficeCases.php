<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Backoffice\Application\Audit\AuditEntryCursor;
use App\Backoffice\Application\Export\ExportListCursor;
use App\Backoffice\UI\Http\Audit\AuditEntryListQuery;
use App\Backoffice\UI\Http\Export\ExportListQuery;
use App\Backoffice\UI\Http\Notification\NotificationListQuery;
use App\Backoffice\UI\Http\Staff\AccessBodyRules;
use App\Backoffice\UI\Http\Staff\StaffAccountListQuery;
use App\Backoffice\UI\Http\Staff\StaffListQuery;
use Symfony\Component\Uid\Uuid;

/**
 * Rows of the input contract of the operations of Backoffice: the parameters of the list of staff accounts and of the
 * exports and imports (author, type, status), each with its own message for every wrong form (the parameters are mixed and checked in a callback).
 */
final class BackofficeCases
{
    private const string STAFF = 'GET /api/v1/admin/staff';
    private const string EXPORTS = 'GET /api/v1/admin/exports';
    private const string NOTIFICATIONS = 'GET /api/v1/admin/notifications';
    private const string IMPORTS = 'GET /api/v1/admin/imports';
    private const string BAD_AUTHOR = 'Autor może mieć tylko wartość mine albo all.';

    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        $staff = InputCase::STAFF;
        // Resets the staff accounts of the in-memory Keycloak, so a valid request is answered.
        $fixture = 'staffDirectory';

        yield ValidatorRows::ofAnotherKind(self::STAFF, $staff, $fixture, 'q', 'q=anna', StaffListQuery::BAD_TERM);
        foreach (['page' => [StaffListQuery::BAD_PAGE, 1000], 'perPage' => [StaffListQuery::BAD_PER_PAGE, 100]] as $parameter => [$title, $max]) {
            foreach (['[]=x', '=abc', '=1.5', '=', '=0', '=-1', '='.($max + 1)] as $invalid) {
                yield InputCase::query(self::STAFF, $staff, $fixture, $parameter, $parameter.$invalid, $parameter.'='.$max, $parameter.$invalid, [[$parameter, $title]]);
            }
        }

        // Closed lists of the filters and the order; the role is a lowercase UUID (an unknown one is an empty page).
        $closed = [
            'roleId' => ['roleId=b3a51c6e-0000-4000-8000-000000000000', StaffAccountListQuery::BAD_ROLE, ['=', '=abc', '=B3A51C6E-0000-4000-8000-000000000000']],
            'status' => ['status=inactive', StaffAccountListQuery::BAD_STATUS, ['=', '=disabled', '=Active']],
            'totp' => ['totp=exempt', StaffAccountListQuery::BAD_TOTP, ['=', '=yes', '=Missing']],
            'sort' => ['sort=-username', StaffAccountListQuery::BAD_SORT, ['=', '=email', '=lastname']],
        ];
        foreach ($closed as $parameter => [$valid, $title, $invalids]) {
            yield ValidatorRows::ofAnotherKind(self::STAFF, $staff, $fixture, $parameter, $valid, $title);
            foreach ($invalids as $invalid) {
                yield InputCase::query(self::STAFF, $staff, $fixture, $parameter, $parameter.$invalid, $valid, $parameter.$invalid, [[$parameter, $title]]);
            }
        }
        yield from IdempotencyKeyRows::of('POST /api/v1/admin/staff', $staff, $fixture,
            '{"username":"jan.nowak","firstName":"Jan","lastName":"Nowak","email":"jan.nowak@example.com","roleIds":[],"permissions":[]}');

        yield from self::roles($staff);

        $none = InputContractFixtures::NONE;
        $cursor = new ExportListCursor(new \DateTimeImmutable(), Uuid::v7()->toRfc4122())->encode();
        // The lists of the export and the import jobs read the same query.
        foreach ([self::EXPORTS, self::IMPORTS] as $list) {
            yield from ValidatorRows::perPage($list, $staff, $none, 100);
            yield from ValidatorRows::after($list, $staff, $none, $cursor);
            yield InputCase::query($list, $staff, $none, 'after', 'after=abc', 'after='.$cursor, 'after=abc', [['after', 'Kursor stronicowania jest nieprawidłowy.']]);
            yield ValidatorRows::ofAnotherKind($list, $staff, $none, 'author', 'author=mine', self::BAD_AUTHOR);
            yield InputCase::query($list, $staff, $none, 'author', 'author=everyone', 'author=mine', 'author=everyone', [['author', self::BAD_AUTHOR]]);
            // Closed lists of the kind of the jobs: products and completed are both an export's and an import's.
            foreach (['type' => ['products', ExportListQuery::BAD_TYPE], 'status' => ['completed', ExportListQuery::BAD_STATUS]] as $parameter => [$valid, $title]) {
                yield ValidatorRows::ofAnotherKind($list, $staff, $none, $parameter, $parameter.'='.$valid, $title);
                foreach (['=', '=unknown', '=Completed'] as $invalid) {
                    yield InputCase::query($list, $staff, $none, $parameter, $parameter.$invalid, $parameter.'='.$valid, $parameter.$invalid, [[$parameter, $title]]);
                }
            }
        }

        yield from self::auditEntries($staff, $none);

        // The personal inbox: the cursor is the UUID of the last notification, the size 1 to 50.
        $before = '0199a000-0000-7000-8000-000000000001';
        foreach (['before[]=x', 'before=', 'before=abc'] as $invalid) {
            yield InputCase::query(self::NOTIFICATIONS, $staff, $none, 'before', $invalid, 'before='.$before, $invalid, [['before', NotificationListQuery::BAD_BEFORE]]);
        }
        foreach (['limit[]=x', 'limit=', 'limit=abc', 'limit=1.5', 'limit=0', 'limit=-1', 'limit=51', 'limit=100'] as $invalid) {
            yield InputCase::query(self::NOTIFICATIONS, $staff, $none, 'limit', $invalid, 'limit=50', $invalid, [['limit', NotificationListQuery::BAD_LIMIT]]);
        }
    }

    /**
     * The audit trail: its keyset, the recorded actor and resource, the names of a type and an action, the days.
     *
     * @param InputCase::STAFF $staff
     *
     * @return iterable<InputCase>
     */
    private static function auditEntries(string $staff, string $none): iterable
    {
        $list = 'GET /api/v1/admin/audit-entries';
        yield from ValidatorRows::perPage($list, $staff, $none, 100);
        $cursor = new AuditEntryCursor(new \DateTimeImmutable(), Uuid::v7()->toRfc4122())->encode();
        yield from ValidatorRows::after($list, $staff, $none, $cursor);
        yield InputCase::query($list, $staff, $none, 'after', 'after=abc', 'after='.$cursor, 'after=abc', [['after', AuditEntryListQuery::BAD_CURSOR]]);
        yield ValidatorRows::ofAnotherKind($list, $staff, $none, 'actorId', 'actorId=anna', AuditEntryListQuery::BAD_ID);
        foreach (['actorId=', 'actorId=a%00b', 'actorId='.str_repeat('a', 256)] as $invalid) {
            yield InputCase::query($list, $staff, $none, 'actorId', $invalid, 'actorId='.str_repeat('a', 255), $invalid, [['actorId', AuditEntryListQuery::BAD_ID]]);
        }
        foreach (['resourceType', 'action'] as $parameter) {
            yield ValidatorRows::ofAnotherKind($list, $staff, $none, $parameter, $parameter.'=promotion', AuditEntryListQuery::BAD_NAME);
            foreach (['=', '=Promotion', '=a-b', '='.str_repeat('a', 33)] as $invalid) {
                yield InputCase::query($list, $staff, $none, $parameter, $parameter.$invalid, $parameter.'='.str_repeat('a', 32), $parameter.$invalid, [[$parameter, AuditEntryListQuery::BAD_NAME]]);
            }
        }
        yield InputCase::query($list, $staff, $none, 'resourceId', 'resourceId=p-1', 'resourceType=promotion&resourceId=p-1', 'resourceId=p-1', [['resourceId', AuditEntryListQuery::RESOURCE_ID_WITHOUT_TYPE]]);
        foreach (['from', 'to'] as $day) {
            yield ValidatorRows::ofAnotherKind($list, $staff, $none, $day, $day.'=2026-12-01', AuditEntryListQuery::BAD_DAY);
            foreach (['=', '=2026-02-30', '=1999-12-31', '=2026-12-1'] as $invalid) {
                yield InputCase::query($list, $staff, $none, $day, $day.$invalid, $day.'=2026-12-01', $day.$invalid, [[$day, AuditEntryListQuery::BAD_DAY]]);
            }
        }
    }

    /**
     * The roles: the version of a deletion, the members of a role like the staff list, the cursor of the history of a role and of a member.
     *
     * @param InputCase::STAFF $staff
     *
     * @return iterable<InputCase>
     */
    private static function roles(string $staff): iterable
    {
        $members = 'GET /api/v1/admin/roles/{id}/members';
        $fixture = 'roleWithMember';

        foreach (['expectedVersion[]=1', 'expectedVersion=', 'expectedVersion=abc', 'expectedVersion=-1', 'expectedVersion=1.5', 'expectedVersion=01'] as $invalid) {
            yield InputCase::query('DELETE /api/v1/admin/roles/{id}', $staff, 'role', 'expectedVersion', $invalid, 'expectedVersion={version}', $invalid, [['expectedVersion', AccessBodyRules::EXPECTED_VERSION]]);
        }

        yield ValidatorRows::ofAnotherKind($members, $staff, $fixture, 'q', 'q=anna', StaffListQuery::BAD_TERM);
        foreach (['page' => [StaffListQuery::BAD_PAGE, 1000], 'perPage' => [StaffListQuery::BAD_PER_PAGE, 100]] as $parameter => [$title, $max]) {
            foreach (['[]=x', '=abc', '=1.5', '=', '=0', '=-1', '='.($max + 1)] as $invalid) {
                yield InputCase::query($members, $staff, $fixture, $parameter, $parameter.$invalid, $parameter.'='.$max, $parameter.$invalid, [[$parameter, $title]]);
            }
        }

        $before = '0199a000-0000-7000-8000-000000000001';
        foreach (['GET /api/v1/admin/roles/{id}/history' => 'role', 'GET /api/v1/admin/staff/{id}/history' => 'staffDirectory'] as $history => $historyFixture) {
            foreach (['before[]=x', 'before=abc'] as $invalid) {
                yield InputCase::query($history, $staff, $historyFixture, 'before', $invalid, 'before='.$before, $invalid, [['before', 'Kursor musi być identyfikatorem zmiany.']]);
            }
        }
    }
}
