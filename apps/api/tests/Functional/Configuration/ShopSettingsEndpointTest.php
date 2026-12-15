<?php

declare(strict_types=1);

namespace App\Tests\Functional\Configuration;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use App\Tests\Unit\Ordering\SpyLogger;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The settings of the shop in the panel (/api/v1/admin/shop-settings, docs/features/invoicing/spec.md, C1) on
 * PostgreSQL (shop_test, rolled back after each test). The texts of the seller beyond the cases here are in the
 * contract of texts (ConfigurationTextRows).
 */
final class ShopSettingsEndpointTest extends WebTestCase
{
    use GrantsStaffAccess;
    private const string PATH = '/api/v1/admin/shop-settings';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
    }

    public function testAnAdministratorReadsTheSettingsTheMigrationCreated(): void
    {
        $settings = $this->send('GET');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['sellerName' => 'Sklep Demo sp. z o.o.', 'sellerNip' => '1234563218', 'sellerStreet' => 'ul. Przykładowa 1', 'sellerPostalCode' => '00-001', 'sellerCity' => 'Warszawa', 'sellerCountry' => 'PL', 'ksefEnabled' => true, 'ksefSimulateRejections' => false, 'version' => 1],
            $settings,
        );
        $this->assertKeysMatchSchema($settings, 'ShopSettingsResponse');
        $this->assertNotStored();
    }

    public function testAnAdministratorChangesTheSettings(): void
    {
        $settings = $this->send('PUT', $this->body(['sellerName' => " Sklep Żółw\u{A0}", 'sellerNip' => '526-025-02-74', 'ksefEnabled' => false, 'ksefSimulateRejections' => true]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['sellerName' => 'Sklep Żółw', 'sellerNip' => '5260250274', 'sellerStreet' => 'ul. Długa 5/3', 'sellerPostalCode' => '90-001', 'sellerCity' => 'Łódź', 'sellerCountry' => 'PL', 'ksefEnabled' => false, 'ksefSimulateRejections' => true, 'version' => 2],
            $settings,
        );
        $this->assertNotStored();
        self::assertSame($settings, $this->send('GET'));
    }

    public function testAChangedRevisionIsLoggedAfterTheSaveWithTheFieldNamesOnly(): void
    {
        $this->client->disableReboot();
        $logger = new SpyLogger();
        self::getContainer()->set('logger', $logger);
        $this->send('PUT', $this->body());
        $this->send('PUT', $this->body(['sellerCity' => 'Gdynia', 'version' => 2]));
        $this->send('PUT', $this->body(['sellerCity' => 'Gdynia', 'version' => 3]));

        $records = array_values(array_filter($logger->records, static fn (array $record): bool => 'shop_settings_revised' === $record[1] && ['sellerCity'] === $record[2]['fields']));
        self::assertCount(1, $records, 'The revision of the city is logged once, the one that changes nothing is not.');
        self::assertSame(3, $records[0][2]['version']);
        self::assertIsString($records[0][2]['actor']);
        self::assertStringNotContainsString('Gdynia', json_encode($records[0][2], \JSON_THROW_ON_ERROR));
    }

    public function testAChangeOfAnotherVersionIsAConflictAndChangesNothing(): void
    {
        $this->send('PUT', $this->body());
        self::assertResponseStatusCodeSame(200);

        $this->send('PUT', $this->body(['sellerName' => 'Inny sklep']));

        $problem = $this->assertProblem(409);
        self::assertSame('Ustawienia sklepu zostały w międzyczasie zmienione. Odśwież je i spróbuj ponownie.', $problem['detail']);
        self::assertSame(['seller_name' => 'Sklep Żółw', 'version' => 2], $this->connection->fetchAssociative('SELECT seller_name, version FROM configuration_shop_settings'));
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function invalidFields(): iterable
    {
        yield 'a name of 201 characters' => ['sellerName', str_repeat('a', 201), 'Nazwa sprzedawcy może mieć najwyżej 200 znaków.'];
        yield 'a street of 101 characters' => ['sellerStreet', str_repeat('a', 101), 'Ulica może mieć najwyżej 100 znaków.'];
        yield 'a city of 61 characters' => ['sellerCity', str_repeat('a', 61), 'Miejscowość może mieć najwyżej 60 znaków.'];
        yield 'KSeF on as a text' => ['ksefEnabled', 'true', 'Wskaż, czy dokumenty idą do KSeF.'];
        yield 'rejections as null' => ['ksefSimulateRejections', null, 'Wskaż, czy KSeF ma odrzucać dokumenty.'];
        yield 'a version of 0' => ['version', 0, 'Wersja ustawień musi być liczbą całkowitą od 1.'];
        yield 'a version as a text' => ['version', '1', 'Wersja ustawień musi być liczbą całkowitą od 1.'];
    }

    #[DataProvider('invalidFields')]
    public function testAnInvalidFieldIsAViolationAtTheFieldAndChangesNothing(string $field, mixed $value, string $title): void
    {
        $this->send('PUT', $this->body([$field => $value]));

        $problem = $this->assertProblem(422);
        self::assertSame([['propertyPath' => $field, 'title' => $title]], $problem['violations']);
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM configuration_shop_settings'));
    }

    public function testEveryInvalidFieldHasItsViolation(): void
    {
        $this->send('PUT', $this->body(['sellerName' => '', 'sellerNip' => '', 'sellerStreet' => ' ', 'sellerPostalCode' => '', 'sellerCity' => "\u{200B}"]));

        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        self::assertEqualsCanonicalizing(['sellerName', 'sellerNip', 'sellerStreet', 'sellerPostalCode', 'sellerCity'], array_column($problem['violations'], 'propertyPath'));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function otherRoles(): iterable
    {
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE]];
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE]];
        yield 'marketing' => [[DefaultStaffRoles::MARKETING]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('otherRoles')]
    public function testOnlyAnAdministratorReadsAndChangesTheSettings(array $roles): void
    {
        $this->request('GET', null, self::staffWithRoles($roles));
        $this->assertProblem(403);

        $this->request('PUT', json_encode($this->body(), \JSON_THROW_ON_ERROR), self::staffWithRoles($roles));
        $this->assertProblem(403);
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM configuration_shop_settings'));
    }

    public function testACustomerTokenIsRefused(): void
    {
        $this->request('GET', null, TestTokenFactory::customer());

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return [...[
            'sellerName' => 'Sklep Żółw',
            'sellerNip' => '5260250274',
            'sellerStreet' => 'ul. Długa 5/3',
            'sellerPostalCode' => '90-001',
            'sellerCity' => 'Łódź',
            'ksefEnabled' => true,
            'ksefSimulateRejections' => false,
            'version' => 1,
        ], ...$overrides];
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function send(string $method, ?array $body = null): array
    {
        return $this->request($method, null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR), TestTokenFactory::staff(['admin']));
    }

    /**
     * @return array<mixed>
     */
    private function request(string $method, ?string $body, string $token): array
    {
        $this->client->request($method, self::PATH, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], content: $body ?? '');

        $content = (string) $this->client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $decoded = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<mixed>
     */
    private function assertProblem(int $status): array
    {
        self::assertResponseStatusCodeSame($status);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $problem = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);

        return $problem;
    }

    private function assertNotStored(): void
    {
        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
    }

    /**
     * @param array<mixed> $object
     */
    private function assertKeysMatchSchema(array $object, string $schemaName): void
    {
        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi-admin.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['schemas']);
        $schema = $spec['components']['schemas'][$schemaName] ?? null;
        self::assertIsArray($schema, $schemaName.' must be in openapi-admin.json.');
        self::assertIsArray($schema['properties']);
        self::assertEqualsCanonicalizing(array_keys($schema['properties']), array_keys($object), $schemaName.' keys must match the schema.');
    }
}
