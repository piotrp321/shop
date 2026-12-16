<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Backoffice\UI\Http\Staff\RoleRequest;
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
        yield TextRow::phrase('GET /api/v1/admin/roles/{id}/members', InputCase::STAFF, 'roleWithMember', 'Wierzbięta', StaffListQuery::BAD_TERM, StaffListQuery::BAD_TERM,
            phrase: '{staffName}', record: '{staffId}');
        $role = ['name' => 'Obsługa klienta', 'description' => 'Zamówienia i zwroty.', 'permissions' => ['orders.view']];
        foreach (['POST /api/v1/admin/roles' => [InputContractFixtures::NONE, $role], 'PUT /api/v1/admin/roles/{id}' => ['role', [...$role, 'expectedVersion' => 1]]] as $operation => [$fixture, $body]) {
            yield TextRow::required($operation, InputCase::STAFF, $fixture, 'name', 'Obsługa klienta', $body,
                empty: RoleRequest::NAME,
                forbidden: RoleRequest::NAME_CHARACTERS,
                wrongType: RoleRequest::NAME_TYPE,
                stored: TextRow::column('SELECT name FROM backoffice_role WHERE id = :id', ['id' => '{response.id}']));
            yield TextRow::optional($operation, InputCase::STAFF, $fixture, 'description', 'Zamówienia i zwroty.', $body,
                noValue: '',
                forbidden: RoleRequest::DESCRIPTION_CHARACTERS,
                wrongType: RoleRequest::DESCRIPTION_TYPE,
                stored: TextRow::column('SELECT description FROM backoffice_role WHERE id = :id', ['id' => '{response.id}']),
                allowed: "\n");
        }
        // The answer names the job only inside `import`, so the stored name is the one of the newest job.
        yield TextRow::required('POST /api/v1/admin/imports', InputCase::STAFF, InputContractFixtures::NONE, 'fileName', 'ceny.csv', ['type' => 'prices', 'fileName' => null, 'size' => 100],
            empty: self::FILE_NAME,
            forbidden: self::FILE_NAME_CHARACTERS,
            wrongType: self::FILE_NAME_TYPE,
            stored: TextRow::column('SELECT file_name FROM backoffice_import ORDER BY created_at DESC, id DESC LIMIT 1', []));
    }
}
