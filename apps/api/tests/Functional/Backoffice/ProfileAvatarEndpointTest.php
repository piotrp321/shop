<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * POST and DELETE /api/v1/admin/profile/avatar on the test bucket of Garage, modeled on the upload of product images
 * (the limits of PHP are simulated there, the shared checks of the image are tested with that upload).
 */
final class ProfileAvatarEndpointTest extends WebTestCase
{
    use GrantsStaffAccess;
    private const string PATH = '/api/v1/admin/profile/avatar';
    private const string OTHER_STAFF_ID = '0b1f6f0e-7a46-4d0c-8f3e-5d0d3c1f9a77';

    private KernelBrowser $client;
    private string $tmp;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        if (isset($this->tmp) && is_file($this->tmp)) {
            unlink($this->tmp);
        }
        // The test bucket is shared: the catalog reset tests expect it free of objects they did not write.
        $bucket = self::getContainer()->get('test.product_images.storage');
        self::assertInstanceOf(FilesystemOperator::class, $bucket);
        $bucket->deleteDirectory('avatars');
        parent::tearDown();
    }

    public function testAnUploadOfAWarehouseMemberSetsTheAvatarAndMeShowsIt(): void
    {
        $token = self::staffWithRoles([DefaultStaffRoles::WAREHOUSE]);

        $body = $this->upload($this->fixture('sample.jpg'), 'ja.jpg', $token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['url', 'url2x'], array_keys($body));
        self::assertMatchesRegularExpression('#^https?://\S+/.+\.webp$#', self::string($body['url']));
        self::assertStringContainsString('/rs:fill:96:96/', self::string($body['url']));
        self::assertStringContainsString('/rs:fill:192:192/', self::string($body['url2x']));
        self::assertSame($body, $this->me($token)['avatar']);
    }

    public function testTheAvatarOfOneMemberDoesNotChangeAnother(): void
    {
        $this->upload($this->fixture('sample.png'), 'ja.png', self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(200);

        $other = self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE], ['sub' => self::OTHER_STAFF_ID, 'preferred_username' => 'inna']);

        self::assertNull($this->me($other)['avatar']);
        self::assertNotNull($this->me(self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE]))['avatar']);
    }

    public function testDeleteBringsTheDefaultAvatarBack(): void
    {
        $token = self::staffWithRoles([DefaultStaffRoles::MARKETING]);
        $this->upload($this->fixture('sample.webp'), 'ja.webp', $token);
        self::assertNotNull($this->me($token)['avatar']);

        $this->client->request('DELETE', self::PATH, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->me($token)['avatar']);
    }

    public function testATokenWithoutAStaffRoleIsForbidden(): void
    {
        $this->upload($this->fixture('sample.jpg'), 'ja.jpg', TestTokenFactory::staff([]));

        self::assertResponseStatusCodeSame(403);
    }

    public function testMissingTokenIsUnauthorized(): void
    {
        $this->client->request('POST', self::PATH);

        self::assertResponseStatusCodeSame(401);
    }

    public function testAnUnsupportedTypeIsA422(): void
    {
        $body = $this->upload($this->fixture('sample.svg'), 'logo.jpg', self::staffWithRoles([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Nieobsługiwany typ pliku. Wyślij zdjęcie JPEG, PNG, WebP, AVIF albo HEIC.', $body['detail']);
    }

    public function testAFileAboveTenMegabytesIsA422(): void
    {
        $contents = $this->fixture('sample.jpg').str_repeat("\0", 10 * 1024 * 1024);

        $body = $this->upload($contents, 'duze.jpg', self::staffWithRoles([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Plik jest za duży (najwyżej 10 MB).', $body['detail']);
    }

    /**
     * @return iterable<string, array{bool}> whether the file arrives in a field named `file`
     */
    public static function requestsWithoutTheFile(): iterable
    {
        yield 'no file at all' => [false];
        yield 'a field with another name' => [true];
    }

    #[DataProvider('requestsWithoutTheFile')]
    public function testARequestWithoutTheFileIsA422(bool $otherField): void
    {
        $files = $otherField ? ['photo' => $this->uploaded($this->fixture('sample.jpg'), 'a.jpg')] : [];
        $this->client->request('POST', self::PATH, files: $files, server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staffWithRoles([DefaultStaffRoles::WAREHOUSE])]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Wybierz plik ze zdjęciem.', $this->decoded()['detail']);
    }

    /**
     * @return array<mixed>
     */
    private function upload(string $contents, string $name, string $token): array
    {
        $this->client->request('POST', self::PATH, files: ['file' => $this->uploaded($contents, $name)], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return $this->decoded();
    }

    /**
     * @return array<mixed>
     */
    private function me(string $token): array
    {
        $this->client->request('GET', '/api/v1/admin/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(200);

        return $this->decoded();
    }

    /**
     * @return array<mixed>
     */
    private function decoded(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function uploaded(string $contents, string $name): UploadedFile
    {
        $this->tmp = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($this->tmp, $contents);

        return new UploadedFile($this->tmp, $name, null, \UPLOAD_ERR_OK, true);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/images/'.$name);
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
