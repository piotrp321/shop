<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Tests\Support\Contract\ApiContract;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\RSAKey;
use Jose\Component\KeyManagement\JWKFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class StaffMeEndpointTest extends WebTestCase
{
    use GrantsStaffAccess;

    public function testValidStaffTokenReturnsTheStaffMember(): void
    {
        $client = $this->requestStaffMe(TestTokenFactory::staff(['admin', 'offline_access', 'uma_authorization']));

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('application/json', (string) $client->getResponse()->headers->get('Content-Type'));
        self::assertSame(
            ['id' => TestTokenFactory::STAFF_ID, 'username' => 'admin', 'name' => null, 'email' => null, 'avatar' => null, 'superAdmin' => true, 'roles' => [], 'permissions' => P::all()],
            $this->json($client->getResponse()),
        );
        self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testNameAndEmailComeFromTheClaimsOfTheToken(): void
    {
        $client = $this->requestStaffMe(TestTokenFactory::staff(['support'], ['name' => '  Anna Zielińska ', 'email' => 'anna@example.com']));

        self::assertResponseStatusCodeSame(200);
        $me = $this->json($client->getResponse());
        self::assertSame('Anna Zielińska', $me['name']);
        self::assertSame('anna@example.com', $me['email']);
        self::assertNull($me['avatar']);
    }

    public function testANameOfOnlyInvisibleCharactersOrWithControlCharactersIsNoName(): void
    {
        $client = $this->requestStaffMe(TestTokenFactory::staff(['support'], ['name' => "\u{00A0}\u{200B}", 'email' => "anna\u{0000}@example.com"]));

        self::assertResponseStatusCodeSame(200);
        $me = $this->json($client->getResponse());
        self::assertNull($me['name']);
        self::assertNull($me['email']);
    }

    /**
     * The roles by name and the effective permissions, the sum of the roles and the direct permissions in the order of the
     * catalog (docs/features/staff-rbac/spec.md, "Semantyka"); a business role of the realm in the token gives nothing.
     */
    public function testRolesAndPermissionsComeFromTheDatabase(): void
    {
        $client = static::createClient();
        $token = self::staffWithAccess([DefaultStaffRoles::WAREHOUSE, DefaultStaffRoles::FINANCE], [P::STAFF_VIEW], ['realm_access' => ['roles' => ['support', 'marketing']]]);
        $client->request('GET', '/api/v1/admin/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(200);
        $me = $this->json($client->getResponse());
        self::assertFalse($me['superAdmin']);
        self::assertSame([['id' => DefaultStaffRoles::FINANCE, 'name' => 'Finanse'], ['id' => DefaultStaffRoles::WAREHOUSE, 'name' => 'Magazyn']], $me['roles']);
        $roles = DefaultStaffRoles::all();
        self::assertSame(P::ordered([...$roles[DefaultStaffRoles::WAREHOUSE]['permissions'], ...$roles[DefaultStaffRoles::FINANCE]['permissions'], P::STAFF_VIEW]), $me['permissions']);
    }

    public function testResponseMatchesTheStaffMeResponseSchemaOfTheExportedSpecification(): void
    {
        $client = $this->requestStaffMe(TestTokenFactory::staff(['admin']));

        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi-admin.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['paths']);
        self::assertArrayHasKey('/api/v1/admin/me', $spec['paths']);
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['schemas']);
        $schema = $spec['components']['schemas']['StaffMeResponse'];
        self::assertIsArray($schema);
        self::assertIsArray($schema['properties']);
        self::assertEqualsCanonicalizing(array_keys($schema['properties']), array_keys($this->json($client->getResponse())));
    }

    public function testMissingTokenIsUnauthorized(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/v1/admin/me');

        $this->assertUnauthorized($client->getResponse());
    }

    /**
     * @return iterable<string, array{\Closure(): string}>
     */
    public static function invalidTokens(): iterable
    {
        yield 'customer token (other issuer)' => [static fn (): string => TestTokenFactory::customer()];
        yield 'customer audience' => [static fn (): string => TestTokenFactory::staff(['admin'], ['aud' => 'shop-api'])];
        yield 'admin client id as audience' => [static fn (): string => TestTokenFactory::staff(['admin'], ['aud' => 'admin'])];
        yield 'backoffice audience with shop issuer' => [static fn (): string => TestTokenFactory::staff(['admin'], ['iss' => TestTokenFactory::issuer('shop')])];
        yield 'expired' => [static fn (): string => TestTokenFactory::staff(['admin'], ['iat' => time() - 600, 'exp' => time() - 1])];
        yield 'not yet valid' => [static fn (): string => TestTokenFactory::staff(['admin'], ['nbf' => time() + 600])];
        yield 'issued in the future' => [static fn (): string => TestTokenFactory::staff(['admin'], ['iat' => time() + 600])];
        yield 'no expiry' => [static fn (): string => TestTokenFactory::staff(['admin'], ['exp' => null])];
        yield 'no audience' => [static fn (): string => TestTokenFactory::staff(['admin'], ['aud' => null])];
        yield 'no issued-at' => [static fn (): string => TestTokenFactory::staff(['admin'], ['iat' => null])];
        yield 'no issuer' => [static fn (): string => TestTokenFactory::staff(['admin'], ['iss' => null])];
        yield 'audience list without the backoffice audience' => [static fn (): string => TestTokenFactory::staff(['admin'], ['aud' => ['account', 'admin']])];
        yield 'empty audience list' => [static fn (): string => TestTokenFactory::staff(['admin'], ['aud' => []])];
        yield 'no username' => [static fn (): string => TestTokenFactory::staff(['admin'], ['preferred_username' => null])];
        yield 'no subject' => [static fn (): string => TestTokenFactory::staff(['admin'], ['sub' => null])];
        yield 'garbage' => [static fn (): string => 'abc'];
        yield 'three garbage segments' => [static fn (): string => 'abc.def.ghi'];
    }

    /**
     * @param \Closure(): string $token
     */
    #[DataProvider('invalidTokens')]
    public function testInvalidTokenIsUnauthorized(\Closure $token): void
    {
        $this->assertUnauthorized($this->requestStaffMe($token())->getResponse());
    }

    public function testTokenSignedWithAnotherKeyIsUnauthorized(): void
    {
        $foreign = JWKFactory::createRSAKey(2048, ['alg' => 'RS256', 'use' => 'sig', 'kid' => 'test-signing-key']);
        $claims = TestTokenFactory::claimsFor('backoffice', ['preferred_username' => 'admin', 'realm_access' => ['roles' => ['admin']]]);

        $this->assertUnauthorized($this->requestStaffMe(TestTokenFactory::sign($claims, $foreign))->getResponse());
    }

    public function testHmacTokenSignedWithThePublicKeyIsUnauthorized(): void
    {
        // Algorithm confusion: HS256 keyed with the public key, which anyone can read from the JWKS.
        $pem = RSAKey::createFromJWK(TestTokenFactory::signingKey()->toPublic())->toPEM();
        $secret = new JWK(['kty' => 'oct', 'k' => rtrim(strtr(base64_encode($pem), '+/', '-_'), '=')]);

        $this->assertUnauthorized($this->requestStaffMe(TestTokenFactory::sign($this->staffClaims(), $secret, 'HS256'))->getResponse());
    }

    public function testUnsignedTokenIsUnauthorized(): void
    {
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part, \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $token = $encode(['alg' => 'none', 'typ' => 'JWT']).'.'.$encode($this->staffClaims()).'.';

        $this->assertUnauthorized($this->requestStaffMe($token)->getResponse());
    }

    public function testTamperedPayloadIsUnauthorized(): void
    {
        [$header, , $signature] = explode('.', TestTokenFactory::staff(['support']));
        $claims = TestTokenFactory::claimsFor('backoffice', ['preferred_username' => 'admin', 'realm_access' => ['roles' => ['admin']]]);
        $payload = rtrim(strtr(base64_encode(json_encode($claims, \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        $this->assertUnauthorized($this->requestStaffMe($header.'.'.$payload.'.'.$signature)->getResponse());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function acceptedAudienceLists(): iterable
    {
        yield 'backoffice audience first' => [['backoffice-api', 'account']];
        yield 'backoffice audience last' => [['account', 'backoffice-api']];
    }

    /**
     * @param list<string> $audience
     */
    #[DataProvider('acceptedAudienceLists')]
    public function testAudienceListContainingTheBackofficeAudienceIsAccepted(array $audience): void
    {
        $client = $this->requestStaffMe(TestTokenFactory::staff(['admin'], ['aud' => $audience]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(TestTokenFactory::STAFF_ID, $this->json($client->getResponse())['id']);
    }

    /**
     * Same extractor rules as on the shop firewall: only "Bearer" with exact case, whitespace and a token that ends
     * the header is a token; anything else is anonymous.
     *
     * The header is a sprintf() format for the token.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function authorizationHeaders(): iterable
    {
        yield 'exact scheme' => ['Bearer %s', 200];
        yield 'two spaces' => ['Bearer  %s', 200];
        yield 'tab separator' => ["Bearer\t%s", 200];
        yield 'lower case scheme' => ['bearer %s', 401];
        yield 'trailing space' => ['Bearer %s ', 401];
        yield 'token only' => ['%s', 401];
    }

    #[DataProvider('authorizationHeaders')]
    public function testAuthorizationHeaderSyntaxIsMatchedAsTheExtractorDefines(string $header, int $status): void
    {
        if ('Bearer %s' !== $header) {
            ApiContract::acceptNonCanonicalInput('the header separates the scheme and the token otherwise than RFC 6750 does');
        }
        $client = static::createClient();
        $client->request('GET', '/api/v1/admin/me', server: ['HTTP_AUTHORIZATION' => \sprintf($header, TestTokenFactory::staff(['admin']))]);

        self::assertResponseStatusCodeSame($status);
        if (401 === $status) {
            $this->assertUnauthorized($client->getResponse());
        }
    }

    /**
     * Paths that reach the staff controller, or nothing at all, must never accept a customer token.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function pathVariants(): iterable
    {
        yield 'percent-encoded segment' => ['/api/v1/%61dmin/me', 401];
        yield 'upper case' => ['/api/v1/ADMIN/me', 404];
        yield 'double slash' => ['/api/v1//admin/me', 404];
        yield 'dot segment' => ['/api/v1/x/../admin/me', 404];
    }

    #[DataProvider('pathVariants')]
    public function testCustomerTokenNeverReachesTheStaffEndpoint(string $path, int $status): void
    {
        $client = static::createClient();
        $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::customer()]);

        self::assertResponseStatusCodeSame($status);
        self::assertStringNotContainsString(TestTokenFactory::CUSTOMER_ID, (string) $client->getResponse()->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private function staffClaims(): array
    {
        return TestTokenFactory::claimsFor('backoffice', ['preferred_username' => 'admin', 'realm_access' => ['roles' => ['admin']]]);
    }

    private function requestStaffMe(string $token): KernelBrowser
    {
        $client = static::createClient();
        $client->request('GET', '/api/v1/admin/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return $client;
    }

    private function assertUnauthorized(Response $response): void
    {
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        self::assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'));
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'Wymagane jest uwierzytelnienie.'],
            $this->json($response),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }
}
