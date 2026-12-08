<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Backoffice\UI\Http\Staff\StaffListQuery;

/**
 * Rows of the text contract of Backoffice: the phrase of the list of staff accounts.
 */
final class BackofficeTextRows
{
    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        yield TextRow::phrase('GET /api/v1/admin/staff', InputCase::STAFF, 'searchedStaff', 'Wierzbięta', StaffListQuery::BAD_TERM, StaffListQuery::BAD_TERM,
            phrase: '{staffName}', record: '{staffId}');
    }
}
