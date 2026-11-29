<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexStatus;
use App\Tests\Support\Search\FaultingHttpClient;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the index says of the version of a product (docs/features/admin-queries/spec.md, D12): the `product_version` of
 * the document that a search sees, and only a search: a read by id (GET, mget) sees a document before the refresh of the
 * index, that is before the list of the panel can show it, so it would confirm a change the list does not have yet.
 */
final class ElasticsearchProductIndexStatusTest extends KernelTestCase
{
    use UsesTemporarySearchAlias;

    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';

    protected function setUp(): void
    {
        $this->maintenance()->setup();
    }

    public function testAProductThatIsNotInTheIndexHasNoVersion(): void
    {
        self::assertNull($this->indexStatus()->indexedVersion(self::ID));
    }

    public function testTheVersionOfTheDocumentIsReadOnceTheIndexHasRefreshed(): void
    {
        $this->write(7);
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        self::assertSame(7, $this->indexStatus()->indexedVersion(self::ID));
    }

    public function testADocumentThatTheSearchDoesNotSeeYetIsNotConfirmed(): void
    {
        $this->write(3);
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
        $this->write(4);

        // Written, readable by id, but not yet refreshed: the list does not have it, so the status must not either.
        $stored = self::esClient()->get(['index' => $this->alias(), 'id' => self::ID]);
        \assert($stored instanceof Elasticsearch);
        self::assertSame(4, self::esValue($stored->asArray(), '_source', 'product_version'));
        self::assertSame(3, $this->indexStatus()->indexedVersion(self::ID));
    }

    public function testTheVersionIsTheOneOfTheDocumentNotTheHighestEverSeen(): void
    {
        $this->write(5);
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
        // A later write of an older version of the product is not rejected by the version of the document, and is what the index holds.
        $this->write(2, documentVersion: 9);
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        self::assertSame(2, $this->indexStatus()->indexedVersion(self::ID));
    }

    public function testADocumentOfAnIndexWithoutTheFieldHasNoVersion(): void
    {
        // An index of an older definition: the document is there, the field is not.
        self::esClient()->index(['index' => $this->alias(), 'id' => self::ID, 'refresh' => 'true', 'body' => ['id' => self::ID]]);

        self::assertNull($this->indexStatus()->indexedVersion(self::ID));
    }

    public function testAnUnreachableIndexIsUnavailable(): void
    {
        $http = new FaultingHttpClient(self::clientFactory()->httpClient(2.0), FaultingHttpClient::REFUSED);
        $status = new ElasticsearchProductIndexStatus(self::clientFactory()->createWith($http), $this->alias());

        $this->expectException(SearchUnavailable::class);
        $status->indexedVersion(self::ID);
    }

    public function testOnlyTheSearchIsUsed(): void
    {
        $http = new RecordingHttpClient(self::clientFactory()->httpClient(2.0));
        new ElasticsearchProductIndexStatus(self::clientFactory()->createWith($http), $this->alias())->indexedVersion(self::ID);

        self::assertCount(1, $http->requests);
        self::assertSame('POST', $http->requests[0]->getMethod());
        self::assertSame('/'.$this->alias().'/_search', $http->requests[0]->getUri()->getPath());
    }

    private function indexStatus(): ElasticsearchProductIndexStatus
    {
        return new ElasticsearchProductIndexStatus(self::clientFactory()->create(2.0), $this->alias());
    }

    private function write(int $productVersion, int $documentVersion = 1): void
    {
        $document = new ProductDocument(self::ID, $documentVersion, 'Kurtka', 'kurtka', '', 'c', 'c', ['c'], ['c'], null, [], [], null, ProductStatus::Published, productVersion: $productVersion);
        new ElasticsearchProductIndexer(self::clientFactory()->create(5.0), $this->alias())->index($document);
    }
}
