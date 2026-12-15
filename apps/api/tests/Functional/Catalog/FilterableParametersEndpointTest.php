<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Catalog\Application\Command\AddFilterableParameter;
use App\Catalog\Application\Command\FilterableParameterExists;
use App\Catalog\Application\Command\FilterableParametersFull;
use App\Tests\Support\Security\GrantsStaffAccess;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The list of filterable parameters in the panel (docs/features/search-completeness/spec.md) on PostgreSQL (shop_test,
 * rolled back after each test): GET, POST and DELETE /api/v1/admin/filterable-parameters. A change writes the list and
 * the row of its reindexing run in one transaction; the batches of the run are tested in ParameterReindexFlowTest.
 */
final class FilterableParametersEndpointTest extends WebTestCase
{
    use GrantsStaffAccess;
    private const string PATH = '/api/v1/admin/filterable-parameters';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->connection->executeStatement('DELETE FROM catalog_filterable_parameter');
        $this->connection->executeStatement('DELETE FROM catalog_category_reindex');
    }

    public function testEveryMethodNeedsAToken(): void
    {
        foreach ([['GET', self::PATH], ['POST', self::PATH], ['DELETE', self::PATH.'/Kraj']] as [$method, $path]) {
            $this->request($method, $path, '{"name":"Kraj"}', null);

            self::assertResponseStatusCodeSame(401, $method);
        }
        self::assertSame(0, $this->rows('catalog_filterable_parameter'));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function rolesThatMayNotChangeProducts(): iterable
    {
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE]];
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE]];
        yield 'no staff role' => [[]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesThatMayNotChangeProducts')]
    public function testOtherStaffMayNotChangeTheListAndAreAskedBeforeTheBody(array $roles): void
    {
        $token = self::staffWithRoles($roles);

        $this->request('POST', self::PATH, '{"garbage"', $token);
        self::assertResponseStatusCodeSame(403);
        $this->request('DELETE', self::PATH.'/Kraj', null, $token);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->rows('catalog_category_reindex'));
    }

    public function testEveryStaffMemberWithARoleMayReadTheListAndOnlyThey(): void
    {
        $this->connection->executeStatement("INSERT INTO catalog_filterable_parameter (name_key, name) VALUES ('kraj', 'Kraj')");

        $this->request('GET', self::PATH, null, self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['items' => [['name' => 'Kraj']]], $this->decode());

        $this->request('GET', self::PATH, null, self::staffWithPermissions([]));
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function managers(): iterable
    {
        yield 'admin' => [DefaultStaffRoles::ADMINISTRATOR];
        yield 'marketing' => [DefaultStaffRoles::MARKETING];
    }

    #[DataProvider('managers')]
    public function testAddingANameListsItAndStartsTheRunInTheSameTransaction(string $role): void
    {
        $this->add('Materiał', $role);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['items' => [['name' => 'Materiał']]], $this->decode());
        $this->add('Kraj', $role);
        self::assertSame(['items' => [['name' => 'Kraj'], ['name' => 'Materiał']]], $this->decode());
        $runs = $this->connection->fetchAllAssociative('SELECT parameter_key, category_id, finished_at FROM catalog_category_reindex ORDER BY parameter_key');
        self::assertSame([
            ['parameter_key' => 'kraj', 'category_id' => null, 'finished_at' => null],
            ['parameter_key' => 'materiał', 'category_id' => null, 'finished_at' => null],
        ], $runs);

        $this->request('GET', self::PATH, null, self::staffWithRoles([$role]));
        self::assertSame(['items' => [['name' => 'Kraj'], ['name' => 'Materiał']]], $this->decode());
    }

    public function testANameIsStoredTrimmedAndTheOneAlreadyThereInAnotherCaseIsAConflictWithoutARun(): void
    {
        $this->add('  Materiał ');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['items' => [['name' => 'Materiał']]], $this->decode());
        self::assertSame(1, $this->rows('catalog_category_reindex'));

        foreach (['MATERIAŁ', 'materiał', 'Materiał'] as $name) {
            $problem = $this->add($name);

            self::assertResponseStatusCodeSame(409);
            self::assertSame(FilterableParameterExists::TYPE, $problem['type']);
            self::assertSame('Ten parametr jest już na liście filtrowalnych.', $problem['detail']);
        }
        self::assertSame(1, $this->rows('catalog_filterable_parameter'));
        self::assertSame(1, $this->rows('catalog_category_reindex'), 'A refused change starts no run.');
    }

    public function testAFullListRefusesAnotherNameWithoutARun(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO catalog_filterable_parameter (name_key, name) SELECT 'p'||n, 'P'||n FROM generate_series(1, ?) AS n",
            [AddFilterableParameter::MAX_NAMES],
        );

        $problem = $this->add('Kraj');

        self::assertResponseStatusCodeSame(409);
        self::assertSame(FilterableParametersFull::TYPE, $problem['type']);
        self::assertSame('Lista parametrów filtrowalnych ma już 500 pozycji.', $problem['detail']);
        self::assertSame(AddFilterableParameter::MAX_NAMES, $this->rows('catalog_filterable_parameter'));
        self::assertSame(0, $this->rows('catalog_category_reindex'));

        // A name already on the full list is still a duplicate, not a full list.
        self::assertSame(FilterableParameterExists::TYPE, $this->add(' p7 ')['type']);

        // One name less and the same request goes through.
        $this->connection->executeStatement("DELETE FROM catalog_filterable_parameter WHERE name_key = 'p1'");
        $this->add('Kraj');
        self::assertResponseStatusCodeSame(201);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNames(): iterable
    {
        yield 'empty' => ['""'];
        yield 'only spaces' => ['"   "'];
        yield 'only a no-break space' => ["\"\u{a0}\""];
        yield 'a colon' => ['"Skala 1:50"'];
        yield 'a control character' => ['"Mate\u0000riał"'];
        yield 'a line separator' => ["\"Mate\u{2028}ria\u{142}\""];
        yield 'over 60 characters' => ['"'.str_repeat('a', 61).'"'];
        yield 'a number' => ['123'];
        yield 'null' => ['null'];
        yield 'a list' => ['["Kraj"]'];
    }

    #[DataProvider('invalidNames')]
    public function testAnInvalidNameIs422WithAPolishViolationOnName(string $name): void
    {
        $problem = $this->send('POST', self::PATH, '{"name":'.$name.'}');

        self::assertResponseStatusCodeSame(422);
        self::assertIsArray($problem['violations']);
        $violation = $problem['violations'][0];
        self::assertIsArray($violation);
        self::assertSame('name', $violation['propertyPath']);
        self::assertIsString($violation['title']);
        self::assertMatchesRegularExpression('/^Nazwa parametru musi /u', $violation['title']);
        self::assertSame(0, $this->rows('catalog_filterable_parameter'));
        self::assertSame(0, $this->rows('catalog_category_reindex'));
    }

    public function testAMissingNameAndInvalidJsonAreRefusedAndNothingIsChanged(): void
    {
        $this->send('POST', self::PATH, '{}');
        self::assertResponseStatusCodeSame(422);
        $this->send('POST', self::PATH, '{"name":');
        self::assertResponseStatusCodeSame(400);

        self::assertSame(0, $this->rows('catalog_filterable_parameter'));
    }

    public function testARemovedNameLeavesTheListAndStartsTheRunInTheSameTransaction(): void
    {
        $this->add('Materiał');
        $this->add('Kraj');

        $this->send('DELETE', self::PATH.'/'.rawurlencode('MATERIAŁ'), null);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['items' => [['name' => 'Kraj']]], $this->decode());
        self::assertSame(3, $this->rows('catalog_category_reindex'));
        self::assertSame(2, $this->connection->fetchOne("SELECT count(*) FROM catalog_category_reindex WHERE parameter_key = 'materiał'"));
    }

    public function testANameThatIsNotOnTheListIsNotFoundAndStartsNoRun(): void
    {
        $this->add('Kraj');

        $problem = $this->send('DELETE', self::PATH.'/'.rawurlencode('Materiał'), null);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('Tego parametru nie ma na liście filtrowalnych.', $problem['detail']);
        self::assertSame(1, $this->rows('catalog_filterable_parameter'));
        self::assertSame(1, $this->rows('catalog_category_reindex'));

        // A name no list can hold (NUL, a line separator) is not found either, before any query with it.
        foreach (["Kr\0aj", "Kr\u{2028}aj"] as $name) {
            $this->send('DELETE', self::PATH.'/'.rawurlencode($name), null);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame(1, $this->rows('catalog_filterable_parameter'));
    }

    /**
     * @return array<mixed>
     */
    private function add(string $name, string $role = DefaultStaffRoles::ADMINISTRATOR): array
    {
        return $this->send('POST', self::PATH, json_encode(['name' => $name], \JSON_THROW_ON_ERROR), $role);
    }

    /**
     * @return array<mixed>
     */
    private function send(string $method, string $path, ?string $body, string $role = DefaultStaffRoles::ADMINISTRATOR): array
    {
        return $this->request($method, $path, $body, self::staffWithRoles([$role]));
    }

    /**
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?string $body, ?string $token): array
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, $path, server: $server, content: $body ?? '');

        return $this->decode();
    }

    /**
     * @return array<mixed>
     */
    private function decode(): array
    {
        $content = (string) $this->client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $decoded = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function rows(string $table): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM '.$table);
        self::assertIsInt($count);

        return $count;
    }
}
