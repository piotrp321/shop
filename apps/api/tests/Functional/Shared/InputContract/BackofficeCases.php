<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Backoffice\Application\Export\ExportListCursor;
use App\Backoffice\UI\Http\Export\ExportListQuery;
use App\Backoffice\UI\Http\Notification\NotificationListQuery;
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

        // The personal inbox: the cursor is the UUID of the last notification, the size 1 to 50.
        $before = '0199a000-0000-7000-8000-000000000001';
        foreach (['before[]=x', 'before=', 'before=abc'] as $invalid) {
            yield InputCase::query(self::NOTIFICATIONS, $staff, $none, 'before', $invalid, 'before='.$before, $invalid, [['before', NotificationListQuery::BAD_BEFORE]]);
        }
        foreach (['limit[]=x', 'limit=', 'limit=abc', 'limit=1.5', 'limit=0', 'limit=-1', 'limit=51', 'limit=100'] as $invalid) {
            yield InputCase::query(self::NOTIFICATIONS, $staff, $none, 'limit', $invalid, 'limit=50', $invalid, [['limit', NotificationListQuery::BAD_LIMIT]]);
        }
    }
}
