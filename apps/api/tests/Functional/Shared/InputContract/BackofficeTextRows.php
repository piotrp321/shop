<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Backoffice\UI\Http\Staff\RoleRequest;
use App\Backoffice\UI\Http\Staff\StaffAccountBodyRules as Rules;
use App\Backoffice\UI\Http\Staff\StaffListQuery;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use Doctrine\DBAL\Connection;

/**
 * Rows of the text contract of Backoffice: the phrase of the list of staff accounts, the names and the address of a
 * staff account and the name of the file of a new import.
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
        yield from self::staffAccounts();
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

    /**
     * The names and the address of a new and of a changed staff account, stored in the in-memory Keycloak of the tests.
     *
     * @return iterable<TextRow>
     */
    private static function staffAccounts(): iterable
    {
        $operations = [
            'POST /api/v1/admin/staff' => ['staffDirectory', ['username' => 'jan.nowak', 'roleIds' => [], 'permissions' => []], '{response.id}', ['Idempotency-Key' => '{idempotencyKey}'], 201],
            'PUT /api/v1/admin/staff/{id}' => ['staffAccount', [], '{id}', [], 200],
        ];
        foreach ($operations as $operation => [$fixture, $rest, $id, $headers, $status]) {
            $body = [...$rest, 'firstName' => 'Jan', 'lastName' => 'Nowak', 'email' => 'jan.nowak@example.com'];
            foreach (['firstName' => ['Jan', Rules::FIRST_NAME_REQUIRED, Rules::FIRST_NAME_INVALID], 'lastName' => ['Żółkiewski', Rules::LAST_NAME_REQUIRED, Rules::LAST_NAME_INVALID]] as $field => [$sample, $empty, $invalid]) {
                yield TextRow::required($operation, InputCase::STAFF, $fixture, $field, $sample, $body,
                    empty: $empty,
                    forbidden: $invalid,
                    wrongType: $empty,
                    stored: self::stored($id, $field),
                    headers: $headers);
            }
            yield TextRow::format($operation, InputCase::STAFF, $fixture, 'email', $body,
                empty: Rules::EMAIL_REQUIRED,
                forbidden: Rules::EMAIL_INVALID,
                wrongType: Rules::EMAIL_INVALID,
                cases: self::emailCases($status),
                stored: self::stored($id, 'email'),
                headers: $headers);
        }
    }

    /**
     * @return list<array{string, string, int, string}>
     */
    private static function emailCases(int $status): array
    {
        $address = 'jan.nowak@example.com';
        $format = Rules::EMAIL_INVALID;
        // 64 + 1 + 189 characters: the longest local part and labels the mailer takes.
        $longest = str_repeat('a', 64).'@'.str_repeat('b', 61).'.'.str_repeat('c', 61).'.'.str_repeat('d', 61).'.com';

        return [
            [$address, $address, $status, $address],
            ['in capitals, stored in lower case', 'Jan.Nowak@Example.COM', $status, $address],
            ['the address between U+00A0', "\u{A0}".$address."\u{A0}", $status, $address],
            ['the address between U+200B', "\u{200B}".$address."\u{200B}", $status, $address],
            ['an address of 254 characters', $longest, $status, $longest],
            ['an address of 255 characters', str_replace('.com', '.comm', $longest), 422, $format],
            ['jan, U+200B, nowak@example.com', "jan\u{200B}nowak@example.com", 422, $format],
            ['jan nowak@example.com', 'jan nowak@example.com', 422, $format],
            ['jan, U+009F, nowak@example.com', "jan\u{9F}nowak@example.com", 422, $format],
        ];
    }

    /**
     * @return \Closure(Connection, array<string, string>): mixed
     */
    private static function stored(string $id, string $field): \Closure
    {
        return static fn (Connection $connection, array $placeholders): mixed => InMemoryStaffDirectory::stored(strtr($id, $placeholders), $field);
    }
}
