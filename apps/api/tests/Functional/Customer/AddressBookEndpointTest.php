<?php

declare(strict_types=1);

namespace App\Tests\Functional\Customer;

use App\Customer\Domain\AddressBook;
use App\Customer\Domain\AddressLimitReached;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The saved addresses of the customer of the token (/api/v1/me/addresses, docs/features/checkout-delivery/spec.md, D1,
 * D2) on PostgreSQL (shop_test, rolled back after each test). The rules of the texts are in the contract of texts
 * (CustomerTextRows).
 */
final class AddressBookEndpointTest extends WebTestCase
{
    private const string PATH = '/api/v1/me/addresses';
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

    public function testTheFirstAddressIsTheDefaultAndTheBookIsKeptInTheOrderOfAddition(): void
    {
        self::assertSame(['items' => []], $this->send('GET', self::PATH));

        $first = $this->send('POST', self::PATH, $this->body(['fullName' => ' Jan Kowalski ', 'phone' => '600 100 200']));
        self::assertResponseStatusCodeSame(201);
        self::assertSame('no-store, private', $this->client->getResponse()->headers->get('Cache-Control'));
        $this->send('POST', self::PATH, $this->body(['street' => 'ul. Biurowa 7']));

        $items = $this->items($this->send('GET', self::PATH));
        self::assertSame([['Jan Kowalski', '+48600100200', 'ul. Długa 5/3', 'PL', true], ['Jan Kowalski', '+48600100200', 'ul. Biurowa 7', 'PL', false]],
            array_map(static fn (array $item): array => [$item['fullName'], $item['phone'], $item['street'], $item['country'], $item['isDefault']], $items));
        self::assertSame($this->items($first)[0]['id'], $items[0]['id']);
    }

    public function testAChangeTheDefaultAndARemovalWorkOnTheirAddress(): void
    {
        $this->send('POST', self::PATH, $this->body());
        $items = $this->items($this->send('POST', self::PATH, $this->body(['street' => 'ul. Biurowa 7'])));
        [$first, $second] = [$items[0]['id'], $items[1]['id']];
        self::assertIsString($first);
        self::assertIsString($second);

        $changed = $this->items($this->send('PUT', self::PATH.'/'.$second, $this->body(['street' => 'ul. Krótka 2', 'city' => 'Kraków'])));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$second, 'ul. Krótka 2', 'Kraków'], [$changed[1]['id'], $changed[1]['street'], $changed[1]['city']]);

        // The default comes first.
        $defaulted = $this->items($this->send('PUT', self::PATH.'/'.$second.'/default'));
        self::assertSame([[$second, true], [$first, false]], array_map(static fn (array $item): array => [$item['id'], $item['isDefault']], $defaulted));

        // The removal of the default leaves the customer without one.
        $left = $this->items($this->send('DELETE', self::PATH.'/'.$second));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([[$first, false]], array_map(static fn (array $item): array => [$item['id'], $item['isDefault']], $left));

        // A later address does not become the default by itself (D2).
        $later = $this->items($this->send('POST', self::PATH, $this->body(['street' => 'ul. Nowa 9'])));
        self::assertSame([false, false], array_column($later, 'isDefault'));
    }

    public function testTheAddressOfAnotherCustomerOrNoneIsNotFoundAndStaysUnchanged(): void
    {
        $id = $this->items($this->send('POST', self::PATH, $this->body()))[0]['id'];
        self::assertIsString($id);
        $other = TestTokenFactory::customer(['sub' => self::OTHER]);

        foreach ([['PUT', '', $this->body(['street' => 'ul. Cudza 1'])], ['PUT', '/default', null], ['DELETE', '', null]] as [$method, $suffix, $body]) {
            $this->request($method, self::PATH.'/'.$id.$suffix, $body, $other);
            self::assertResponseStatusCodeSame(404, $method.$suffix);
            $this->request($method, self::PATH.'/0198f1c2-7a3b-7c4d-8e5f-000000000000'.$suffix, $body, TestTokenFactory::customer());
            self::assertResponseStatusCodeSame(404, $method.$suffix.' of none');
        }
        self::assertSame(['items' => []], $this->request('GET', self::PATH, null, $other));
        self::assertSame([['ul. Długa 5/3', true]], array_map(static fn (array $item): array => [$item['street'], $item['isDefault']], $this->items($this->send('GET', self::PATH))));
    }

    public function testTheTwentyFirstAddressIsAConflictAndSavesNothing(): void
    {
        for ($n = 1; $n <= AddressBook::LIMIT; ++$n) {
            $this->send('POST', self::PATH, $this->body(['street' => 'ul. Długa '.$n]));
        }

        $problem = $this->send('POST', self::PATH, $this->body(['street' => 'ul. Nadmiarowa 1']));

        self::assertResponseStatusCodeSame(409);
        self::assertSame(AddressLimitReached::TYPE, $problem['type'] ?? null);
        self::assertSame(AddressBook::LIMIT, \App\Tests\Integration\Ordering\OrderingFixture::count($this->connection, 'SELECT count(*) FROM customer_address WHERE customer_id = ?', [TestTokenFactory::CUSTOMER_ID]));
    }

    public function testAnInvalidAddressIsUnprocessableWithPolishMessagesAtItsFields(): void
    {
        $problem = $this->send('POST', self::PATH, (object) []);

        self::assertResponseStatusCodeSame(422);
        $violations = \is_array($problem['violations'] ?? null) ? $problem['violations'] : [];
        self::assertSame(['fullName', 'phone', 'street', 'postalCode', 'city'], array_column($violations, 'propertyPath'));
        self::assertIsArray($violations[0]);
        self::assertSame('Imię i nazwisko są wymagane.', $violations[0]['title'] ?? null);
        self::assertSame(0, \App\Tests\Integration\Ordering\OrderingFixture::count($this->connection, 'SELECT count(*) FROM customer_address'));
    }

    public function testATokenOfTheShopIsRequired(): void
    {
        foreach ([null, TestTokenFactory::staff(['admin'])] as $token) {
            foreach ([['GET', null], ['POST', $this->body()]] as [$method, $body]) {
                $this->client->request($method, self::PATH, server: ['CONTENT_TYPE' => 'application/json'] + (null === $token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]), content: null === $body ? '' : json_encode($body, \JSON_THROW_ON_ERROR));
                self::assertResponseStatusCodeSame(401, $method);
            }
        }
        self::assertSame(0, \App\Tests\Integration\Ordering\OrderingFixture::count($this->connection, 'SELECT count(*) FROM customer_address'));
    }

    /**
     * @param array<string, string> $change
     *
     * @return array<string, string>
     */
    private function body(array $change = []): array
    {
        return [...['fullName' => 'Jan Kowalski', 'phone' => '600100200', 'street' => 'ul. Długa 5/3', 'postalCode' => '00-950', 'city' => 'Warszawa'], ...$change];
    }

    /**
     * @param array<mixed> $book
     *
     * @return list<array<string, mixed>>
     */
    private function items(array $book): array
    {
        /** @var list<array<string, mixed>> */
        return $book['items'] ?? [];
    }

    /**
     * @param array<string, string>|object|null $body
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, array|object|null $body = null): array
    {
        return $this->request($method, $path, $body, TestTokenFactory::customer());
    }

    /**
     * @param array<string, string>|object|null $body
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array|object|null $body, string $token): array
    {
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], content: null === $body ? '' : json_encode($body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $decoded = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        return \is_array($decoded) ? $decoded : [];
    }
}
