<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\DemoData\Accounts\GeneratedAccount;
use App\DemoData\Accounts\KeycloakRealmDirectory;
use App\DemoData\Accounts\Person;
use App\Shared\Infrastructure\Keycloak\KeycloakAdminSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The adapter of Keycloak answers only what Keycloak said: a status other than the expected ones is an error of the
 * directory, never an empty answer (an account "without groups" would be skipped by the reconciliation).
 */
final class KeycloakRealmDirectoryTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function errorStatuses(): iterable
    {
        // 401 is renewed once first: testATokenRefusedAgainAfterTheRenewalIsAnError.
        yield 'forbidden' => [403];
        yield 'server error' => [500];
        yield 'unavailable' => [503];
    }

    #[DataProvider('errorStatuses')]
    public function testGroupsOfFailsWhenKeycloakAnswersWithAnError(int $status): void
    {
        $directory = self::directory(new MockResponse('{"error":"unknown_error"}', ['http_code' => $status, 'response_headers' => ['content-type: application/json']]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP '.$status);

        $directory->groupsOf('0b1c2d3e-0000-4000-8000-000000000001');
    }

    public function testGroupsOfIsNullForAnAccountThatDoesNotExist(): void
    {
        $directory = self::directory(new MockResponse('{"error":"User not found"}', ['http_code' => 404, 'response_headers' => ['content-type: application/json']]));

        self::assertNull($directory->groupsOf('0b1c2d3e-0000-4000-8000-000000000001'));
    }

    public function testGroupsOfListsTheIdsOfTheGroups(): void
    {
        $directory = self::directory(new MockResponse('[{"id":"g1","name":"a","path":"/a"},{"id":"g2","name":"b","path":"/b"}]', ['response_headers' => ['content-type: application/json']]));

        self::assertSame(['g1', 'g2'], $directory->groupsOf('0b1c2d3e-0000-4000-8000-000000000001'));
    }

    public function testAnExpiredTokenIsRenewedOnceAndTheRequestSentAgain(): void
    {
        $json = ['response_headers' => ['content-type: application/json']];
        $requests = [];
        $client = new MockHttpClient([
            new MockResponse('{"access_token":"old","expires_in":300}', $json),
            new MockResponse('{"error":"expired"}', ['http_code' => 401] + $json),
            new MockResponse('{"access_token":"new","expires_in":300}', $json),
            new MockResponse('[{"id":"g1","name":"a","path":"/a"}]', $json),
        ], 'http://keycloak.test');
        $directory = new KeycloakRealmDirectory(KeycloakAdminSession::administrator($client, 'http://keycloak.test', 'admin', 'secret'), 'shop');

        self::assertSame(['g1'], $directory->groupsOf('0b1c2d3e-0000-4000-8000-000000000001'));
        self::assertSame(4, $client->getRequestsCount());
    }

    public function testAnImportBatchRefusedWithA401IsSentAgainWithANewToken(): void
    {
        $json = ['response_headers' => ['content-type: application/json']];
        $answers = [
            new MockResponse('{"access_token":"old","expires_in":300}', $json),
            new MockResponse('{"error":"expired"}', ['http_code' => 401] + $json),
            new MockResponse('{"access_token":"new","expires_in":300}', $json),
            new MockResponse('{"added":1,"results":[]}', $json),
        ];
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$answers, &$sent): MockResponse {
            $headers = implode("\n", array_filter(\is_array($options['headers']) ? $options['headers'] : [], 'is_string'));
            $sent[] = [$method, $url, 1 === preg_match('/Bearer (\w+)/', $headers, $token) ? $token[1] : null, $options['body']];

            return array_shift($answers) ?? throw new \LogicException('More requests than prepared answers.');
        });
        $directory = new KeycloakRealmDirectory(KeycloakAdminSession::administrator($client, 'http://keycloak.test', 'admin', 'secret'), 'shop');
        $account = new GeneratedAccount('0b1c2d3e-0000-4000-8000-000000000001', 1, 'a@example.com', 'a@example.com', 'Ala', 'Nowak', false, new Person('Ala', 'Nowak', true, 'ala.nowak', 'example.com', '500100100', 'Prosta 1', '00-001', 'Warszawa'));

        $outcomes = iterator_to_array($directory->import([[$account]], 'customers', 1), false);

        self::assertCount(1, $outcomes);
        self::assertNull($outcomes[0]->rejectedWith);
        self::assertSame(1, $outcomes[0]->added);
        self::assertCount(4, $sent);
        [, $firstUrl, $firstToken, $firstBody] = $sent[1];
        [$method, $secondUrl, $secondToken, $secondBody] = $sent[3];
        self::assertSame('POST', $method);
        self::assertSame('http://keycloak.test/admin/realms/shop/partialImport', $firstUrl);
        self::assertSame($firstUrl, $secondUrl);
        self::assertSame($firstBody, $secondBody);
        self::assertSame('old', $firstToken);
        self::assertSame('new', $secondToken);
    }

    public function testATokenRefusedAgainAfterTheRenewalIsAnError(): void
    {
        $json = ['response_headers' => ['content-type: application/json']];
        $client = new MockHttpClient([
            new MockResponse('{"access_token":"a","expires_in":300}', $json),
            new MockResponse('{}', ['http_code' => 401] + $json),
            new MockResponse('{"access_token":"b","expires_in":300}', $json),
            new MockResponse('{}', ['http_code' => 401] + $json),
        ], 'http://keycloak.test');
        $directory = new KeycloakRealmDirectory(KeycloakAdminSession::administrator($client, 'http://keycloak.test', 'admin', 'secret'), 'shop');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 401');

        $directory->groupsOf('0b1c2d3e-0000-4000-8000-000000000001');
    }

    private static function directory(MockResponse $answer): KeycloakRealmDirectory
    {
        $token = new MockResponse('{"access_token":"t","expires_in":300}', ['response_headers' => ['content-type: application/json']]);

        return new KeycloakRealmDirectory(KeycloakAdminSession::administrator(new MockHttpClient([$token, $answer]), 'http://keycloak.test', 'admin', 'secret'), 'shop');
    }
}
