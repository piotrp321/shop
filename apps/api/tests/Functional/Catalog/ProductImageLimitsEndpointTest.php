<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/product-images/limits: the panel checks the size of a file against it before the upload, because
 * a request above the limit of the proxies is refused without CORS headers and the browser hides the answer (#806).
 */
final class ProductImageLimitsEndpointTest extends WebTestCase
{
    use Factories;
    use ProductAdminEndpointTestTrait;

    private const string PATH = '/api/v1/admin/product-images/limits';

    public function testWithoutATokenTheRequestIsUnauthorized(): void
    {
        $this->api('GET', self::PATH, token: null);

        $this->assertUnauthorized();
    }

    public function testATokenOfTheShopRealmIsUnauthorized(): void
    {
        $this->api('GET', self::PATH, token: TestTokenFactory::customer());

        $this->assertUnauthorized();
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function rolesWithoutTheRight(): iterable
    {
        yield 'support' => [['support']];
        yield 'warehouse' => [['warehouse']];
        yield 'no staff role' => [[]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesWithoutTheRight')]
    public function testStaffWhoCannotUploadIsForbidden(array $roles): void
    {
        $this->api('GET', self::PATH, token: TestTokenFactory::staff($roles));

        $this->assertProblem(403);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function managingRoles(): iterable
    {
        yield 'admin' => [['admin']];
        yield 'marketing' => [['marketing']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('managingRoles')]
    public function testTheLimitIsTheOneTheUploadEnforces(array $roles): void
    {
        $body = $this->api('GET', self::PATH, token: TestTokenFactory::staff($roles));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['maxBytes' => self::getContainer()->getParameter('app.image_upload.max_bytes')], $body);
        self::assertSame(67108864, $body['maxBytes']);
        $this->assertKeysMatchSchema($body, 'ImageUploadLimitsResponse');
        $this->assertPrivateAndNotStored();
    }

    public function testTheLimitIsBelowTheLimitsOfPhp(): void
    {
        // Above upload_max_filesize the API could not answer the file with its own Polish 422 detail.
        $body = $this->api('GET', self::PATH);

        $ini = parse_ini_file(\dirname(__DIR__, 3).'/docker/php/conf.d/app.ini', scanner_mode: \INI_SCANNER_RAW);
        self::assertIsArray($ini);
        self::assertIsInt($body['maxBytes']);
        self::assertLessThanOrEqual(ini_parse_quantity(self::string($ini['upload_max_filesize'])), $body['maxBytes']);
    }
}
