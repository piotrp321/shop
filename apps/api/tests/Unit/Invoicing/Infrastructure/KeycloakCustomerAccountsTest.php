<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Infrastructure;

use App\Invoicing\Infrastructure\Keycloak\KeycloakCustomerAccounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Only 200 and 404 of Keycloak are an answer; anything else, a refused connection and a missing password mean the
 * account is not known, so its details are kept.
 */
final class KeycloakCustomerAccountsTest extends TestCase
{
    private const string ID = '0b1c2d3e-0000-4000-8000-000000000001';

    public function testAnExistingAccountIsFoundAndADeletedOneIsNot(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $method.' '.$url;

            return match (true) {
                str_contains($url, '/token') => new MockResponse('{"access_token":"t","expires_in":300}', ['response_headers' => ['content-type: application/json']]),
                str_ends_with($url, '/'.self::ID) => new MockResponse('{"id":"'.self::ID.'"}', ['response_headers' => ['content-type: application/json']]),
                default => new MockResponse('{"error":"User not found"}', ['http_code' => 404, 'response_headers' => ['content-type: application/json']]),
            };
        });
        $accounts = new KeycloakCustomerAccounts($client, 'http://keycloak.test', 'secret');

        self::assertTrue($accounts->exists(self::ID));
        self::assertFalse($accounts->exists('0b1c2d3e-0000-4000-8000-000000000002'));
        self::assertContains('GET http://keycloak.test/admin/realms/shop/users/'.self::ID, $requested);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function errorStatuses(): iterable
    {
        yield 'unauthorized' => [401];
        yield 'forbidden' => [403];
        yield 'server error' => [500];
        yield 'unavailable' => [503];
    }

    #[DataProvider('errorStatuses')]
    public function testAnyOtherStatusIsNoAnswer(int $status): void
    {
        $accounts = new KeycloakCustomerAccounts($this->client(new MockResponse('{}', ['http_code' => $status])), 'http://keycloak.test', 'secret');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP '.$status);

        $accounts->exists(self::ID);
    }

    public function testAKeycloakThatIsNotReachableIsNoAnswer(): void
    {
        $accounts = new KeycloakCustomerAccounts($this->client(new MockResponse('', ['error' => 'connection refused'])), 'http://keycloak.test', 'secret');

        $this->expectException(\RuntimeException::class);

        $accounts->exists(self::ID);
    }

    public function testWithoutAPasswordNothingIsAsked(): void
    {
        $accounts = new KeycloakCustomerAccounts(new MockHttpClient([]), 'http://keycloak.test', null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('KC_BOOTSTRAP_ADMIN_PASSWORD');

        $accounts->exists(self::ID);
    }

    private function client(MockResponse $answer): MockHttpClient
    {
        return new MockHttpClient([new MockResponse('{"access_token":"t","expires_in":300}', ['response_headers' => ['content-type: application/json']]), $answer]);
    }
}
