<?php

declare(strict_types=1);

namespace App\Tests\Functional\Invoicing;

use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The remembered billing details of the customer of the token (/api/v1/me/billing-details,
 * docs/features/invoicing/spec.md, F4) on PostgreSQL (shop_test, rolled back after each test). The rules are those of
 * the billing details of an order (BillingProfileTest); the texts beyond the cases here are in the contract of texts
 * (InvoicingTextRows).
 */
final class BillingDetailsEndpointTest extends WebTestCase
{
    private const string PATH = '/api/v1/me/billing-details';
    private const string OTHER = 'kc-other-customer';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
    }

    public function testACustomerWithoutDetailsGetsA404(): void
    {
        $problem = $this->send('GET');

        $this->assertProblem(404, $problem);
        self::assertSame('Brak zapamiętanych danych do faktury.', $problem['detail']);
    }

    public function testACustomerSavesReadsAndChangesTheirDetails(): void
    {
        $saved = $this->send('PUT', $this->body(['name' => " Firma Żółw\u{A0}", 'nip' => '526-025-02-74']));

        self::assertResponseStatusCodeSame(200);
        $expected = ['type' => 'company', 'name' => 'Firma Żółw', 'nip' => '5260250274', 'street' => 'ul. Długa 5/3', 'postalCode' => '90-001', 'city' => 'Łódź', 'country' => 'PL'];
        self::assertSame($expected, $saved);
        $this->assertPrivateAndNotStored();
        self::assertSame($expected, $this->send('GET'));
        $this->assertKeysMatchSchema($saved, 'BillingDetailsResponse');

        $person = $this->send('PUT', $this->body(['type' => 'person', 'name' => 'Anna Nowak', 'nip' => null]));

        self::assertSame(['type' => 'person', 'name' => 'Anna Nowak', 'nip' => null, 'street' => 'ul. Długa 5/3', 'postalCode' => '90-001', 'city' => 'Łódź', 'country' => 'PL'], $person);
        self::assertSame(1, $this->profiles(TestTokenFactory::CUSTOMER_ID));
    }

    public function testARemovalLeavesNothingPersonalAndIsIdempotent(): void
    {
        $this->send('PUT', $this->body());

        $this->send('DELETE');
        self::assertResponseStatusCodeSame(204);
        $this->assertPrivateAndNotStored();
        $this->send('DELETE');
        self::assertResponseStatusCodeSame(204);

        $this->assertProblem(404, $this->send('GET'));
        self::assertSame(
            [['type' => null, 'name' => null, 'nip' => null, 'street' => null, 'postal_code' => null, 'city' => null]],
            $this->connection->fetchAllAssociative('SELECT type, name, nip, street, postal_code, city FROM invoicing_billing_profile WHERE customer_id = ?', [TestTokenFactory::CUSTOMER_ID]),
        );
        self::assertSame('Anna Nowak', $this->send('PUT', $this->body(['type' => 'person', 'name' => 'Anna Nowak', 'nip' => '']))['name'] ?? null, 'saved again after a removal');
    }

    public function testEachCustomerSeesAndChangesOnlyTheirOwnDetails(): void
    {
        $this->send('PUT', $this->body());

        $other = TestTokenFactory::customer(['sub' => self::OTHER]);
        $this->assertProblem(404, $this->request('GET', null, $other));
        $this->request('PUT', json_encode($this->body(['name' => 'Inna firma']), \JSON_THROW_ON_ERROR), $other);
        self::assertResponseStatusCodeSame(200);
        $this->request('DELETE', null, $other);

        self::assertSame('Firma Żółw', $this->send('GET')['name'] ?? null);
    }

    public function testATokenOfTheShopIsRequired(): void
    {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            foreach ([null, TestTokenFactory::staff(['admin'])] as $token) {
                $this->client->request($method, self::PATH, server: ['CONTENT_TYPE' => 'application/json'] + (null === $token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]), content: json_encode($this->body(), \JSON_THROW_ON_ERROR));
                self::assertResponseStatusCodeSame(401, $method);
            }
        }
        self::assertSame(0, $this->profiles());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<array{string, string}>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'another type' => [['type' => 'firm'], [['type', 'Wybierz firmę albo osobę prywatną.']]];
        yield 'a type as a number' => [['type' => 1], [['type', 'Wybierz firmę albo osobę prywatną.']]];
        yield 'a company without a NIP' => [['nip' => null], [['nip', 'NIP jest wymagany dla firmy.']]];
        yield 'a NIP with a wrong checksum' => [['nip' => '5260250275'], [['nip', 'NIP ma niepoprawną sumę kontrolną.']]];
        yield 'a NIP as a number' => [['nip' => 5260250274], [['nip', 'NIP musi mieć 10 cyfr.']]];
        yield 'a person with a NIP' => [['type' => 'person'], [['nip', 'Osoba prywatna nie podaje NIP.']]];
        yield 'a name of 201 characters' => [['name' => str_repeat('ż', 201)], [['name', 'Nazwa albo imię i nazwisko mogą mieć najwyżej 200 znaków.']]];
        yield 'a name as a number' => [['name' => 5], [['name', 'Nazwa albo imię i nazwisko są wymagane.']]];
        yield 'a postal code as a number' => [['postalCode' => 90001], [['postalCode', 'Podaj kod pocztowy w formacie 00-000.']]];
        yield 'a city of 61 characters' => [['city' => str_repeat('ł', 61)], [['city', 'Miejscowość może mieć najwyżej 60 znaków.']]];
    }

    /**
     * @param array<string, mixed>        $overrides
     * @param list<array{string, string}> $violations
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidFieldIsAViolationAtTheFieldAndChangesNothing(array $overrides, array $violations): void
    {
        $problem = $this->send('PUT', $this->body($overrides));

        $this->assertProblem(422, $problem);
        self::assertSame(array_map(static fn (array $v): array => ['propertyPath' => $v[0], 'title' => $v[1]], $violations), $problem['violations']);
        self::assertSame(0, $this->profiles());
    }

    public function testAnEmptyObjectHasAViolationAtEveryRequiredField(): void
    {
        $problem = $this->send('PUT', []);

        $this->assertProblem(422, $problem);
        self::assertIsArray($problem['violations']);
        self::assertSame(['type', 'name', 'street', 'postalCode', 'city'], array_column($problem['violations'], 'propertyPath'));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return [...['type' => 'company', 'name' => 'Firma Żółw', 'nip' => '5260250274', 'street' => 'ul. Długa 5/3', 'postalCode' => '90-001', 'city' => 'Łódź'], ...$overrides];
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function send(string $method, ?array $body = null): array
    {
        return $this->request($method, null === $body ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR), TestTokenFactory::customer());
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
     * The rows of the table, of one customer or of all.
     */
    private function profiles(?string $customerId = null): int
    {
        $count = null === $customerId
            ? $this->connection->fetchOne('SELECT count(*) FROM invoicing_billing_profile')
            : $this->connection->fetchOne('SELECT count(*) FROM invoicing_billing_profile WHERE customer_id = ?', [$customerId]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @param array<mixed> $problem
     */
    private function assertProblem(int $status, array $problem): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame($status, $problem['status'] ?? null);
        $this->assertPrivateAndNotStored();
    }

    private function assertPrivateAndNotStored(): void
    {
        $directives = array_map(trim(...), explode(',', (string) $this->client->getResponse()->headers->get('Cache-Control')));
        self::assertEqualsCanonicalizing(['private', 'no-store'], $directives);
    }

    /**
     * @param array<mixed> $body
     */
    private function assertKeysMatchSchema(array $body, string $name): void
    {
        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        $components = $spec['components'] ?? null;
        self::assertIsArray($components);
        $schemas = $components['schemas'] ?? null;
        self::assertIsArray($schemas);
        $schema = $schemas[$name] ?? null;
        self::assertIsArray($schema, $name);
        $properties = $schema['properties'] ?? null;
        self::assertIsArray($properties, $name);
        self::assertEqualsCanonicalizing(array_keys($properties), array_keys($body));
    }
}
