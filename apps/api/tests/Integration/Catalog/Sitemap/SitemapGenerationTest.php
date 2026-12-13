<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Sitemap;

use App\Catalog\Application\Port\SitemapFiles;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use AsyncAws\S3\S3Client;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;

/**
 * The sitemap written by `catalog:sitemap:generate` to the test bucket of Garage: gzip files with the headers that
 * Varnish and crawlers need, read back through S3, and the Varnish purge after the run (docs/features/seo/spec.md).
 */
final class SitemapGenerationTest extends KernelTestCase
{
    use Factories;

    private const string BUCKET = 'sitemaps-test';

    protected function setUp(): void
    {
        // Only the test bucket is cleared, whatever the container is configured with; a test that wrote elsewhere would
        // not find its files there and fail.
        $this->clearBucket();
    }

    protected function tearDown(): void
    {
        $this->clearBucket();
        parent::tearDown();
    }

    public function testAFileIsStoredCompressedWithItsHeadersAndCanBeListedAndDeleted(): void
    {
        $files = $this->files();

        $files->write('sitemaps/products/a.xml', '<urlset>zażółć</urlset>');
        $files->write('sitemap.xml', '<sitemapindex/>');

        $object = $this->s3()->getObject(['Bucket' => self::BUCKET, 'Key' => 'sitemaps/products/a.xml']);
        self::assertSame('gzip', $object->getContentEncoding());
        self::assertSame('application/xml; charset=utf-8', $object->getContentType());
        self::assertSame('public, max-age=300', $object->getCacheControl());
        // The stored object is the compressed file; the HTTP client unpacks the body it reads.
        self::assertSame(\strlen((string) gzencode('<urlset>zażółć</urlset>', 6)), $object->getContentLength());
        self::assertSame('<urlset>zażółć</urlset>', $object->getBody()->getContentAsString());

        $listed = iterator_to_array($files->list('sitemaps/products/'));
        self::assertSame(['sitemaps/products/a.xml'], array_keys($listed));
        self::assertEqualsWithDelta(new \DateTimeImmutable(), $listed['sitemaps/products/a.xml'], 60);

        $files->delete('sitemaps/products/a.xml');

        self::assertSame([], iterator_to_array($files->list('sitemaps/products/')));
    }

    public function testTheCommandWritesTheWholeSitemapAndPurgesItInVarnish(): void
    {
        $cache = new SpyStorefrontCache();
        self::getContainer()->set(HttpStorefrontCache::class, $cache);
        $this->createProducts(4, [2]);

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('catalog:sitemap:generate'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('2 chunks, 3 products', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
        $index = $this->read('sitemap.xml');
        self::assertSame(3, substr_count($index, '<sitemap>'));
        self::assertStringContainsString('/sitemaps/listing.xml</loc>', $index);
        self::assertMatchesRegularExpression('~/p[1-9][0-9]*-produkt-1</loc>~', $this->read('sitemaps/products/eyJmIjpudWxsLCJ0IjoiMDAwMDAwMDAtMDAwMC00MDAwLTgwMDAtMDAwMDAwMDAwMDA0In0.xml'));
        self::assertStringNotContainsString('-produkt-2<', $this->read('sitemaps/products/eyJmIjpudWxsLCJ0IjoiMDAwMDAwMDAtMDAwMC00MDAwLTgwMDAtMDAwMDAwMDAwMDA0In0.xml'));
        self::assertSame(['purgeSitemap'], $cache->calls);
    }

    /**
     * @param list<int> $drafts
     */
    private function createProducts(int $count, array $drafts): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $products = new DoctrineProductRepository($entityManager);
        for ($number = 1; $number <= $count; ++$number) {
            $products->save(ProductFactory::createOne([
                'id' => \sprintf('00000000-0000-4000-8000-%012d', $number),
                'name' => 'Produkt '.$number,
                'mainCategory' => $category,
                'status' => \in_array($number, $drafts, true) ? ProductStatus::Draft : ProductStatus::Published,
            ]), null, null, new \DateTimeImmutable());
        }
    }

    private function read(string $key): string
    {
        return $this->s3()->getObject(['Bucket' => self::BUCKET, 'Key' => $key])->getBody()->getContentAsString();
    }

    private function clearBucket(): void
    {
        foreach ($this->s3()->listObjectsV2(['Bucket' => self::BUCKET])->getContents() as $object) {
            $this->s3()->deleteObject(['Bucket' => self::BUCKET, 'Key' => (string) $object->getKey()]);
        }
    }

    private function files(): SitemapFiles
    {
        $files = self::getContainer()->get(SitemapFiles::class);
        self::assertInstanceOf(SitemapFiles::class, $files);

        return $files;
    }

    private function s3(): S3Client
    {
        $client = self::getContainer()->get('app.s3_client');
        self::assertInstanceOf(S3Client::class, $client);

        return $client;
    }
}
