<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Backoffice\UI\Http\Staff\StaffListQuery;

/**
 * Rows of the text contract of Backoffice: the phrase of the list of staff accounts and the name of the file of a new import.
 */
final class BackofficeTextRows
{
    private const string FILE_NAME = 'Nazwa pliku jest wymagana.';
    private const string FILE_NAME_CHARACTERS = 'Nazwa pliku zawiera niedozwolone znaki.';
    private const string FILE_NAME_TYPE = 'Nazwa pliku musi być tekstem.';

    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        yield TextRow::phrase('GET /api/v1/admin/staff', InputCase::STAFF, 'searchedStaff', 'Wierzbięta', StaffListQuery::BAD_TERM, StaffListQuery::BAD_TERM,
            phrase: '{staffName}', record: '{staffId}');
        // The answer names the job only inside `import`, so the stored name is the one of the newest job.
        yield TextRow::required('POST /api/v1/admin/imports', InputCase::STAFF, InputContractFixtures::NONE, 'fileName', 'ceny.csv', ['type' => 'prices', 'fileName' => null, 'size' => 100],
            empty: self::FILE_NAME,
            forbidden: self::FILE_NAME_CHARACTERS,
            wrongType: self::FILE_NAME_TYPE,
            stored: TextRow::column('SELECT file_name FROM backoffice_import ORDER BY created_at DESC, id DESC LIMIT 1', []));
    }
}
