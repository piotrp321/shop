<?php

declare(strict_types=1);

namespace App\Tests\Integration\Review\Export;

use App\Catalog\Application\Query\GetProductLabels;
use App\Review\Application\Port\ProductLabels;
use App\Review\UI\Http\Export\ReviewExportQuery;
use App\Review\UI\Http\Export\ReviewExportSource;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * The export of the list of the reviews (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4) on shop_test (rolled
 * back after each test): the keyset on the id newest first, the status filter of the list, no review first written after
 * the start of the job, and an edited review exported once.
 */
final class ReviewExportSourceTest extends KernelTestCase
{
    private const string STARTED_AT = '2026-12-01 12:00:00+00:00';
    private const string PRODUCT = '0193a1b2-0000-7000-8000-00000000c0de';

    private Connection $connection;
    private ReviewExportSource $source;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $labels = self::getContainer()->get(ProductLabels::class);
        \assert($labels instanceof ProductLabels);
        $this->source = new ReviewExportSource($bus, $labels);
        $connection->executeStatement('DELETE FROM review_product_review');
    }

    public function testTheHeaderAndTheRows(): void
    {
        self::assertSame(['produkt', 'ocena', 'tresc', 'autor', 'status', 'napisana', 'id_produktu', 'id_opinii'], $this->source->header());
        $older = $this->review('2026-11-10 10:00:00+00:00', 'approved', 'Wygodne buty');
        $newer = $this->review('2026-11-11 10:00:00+00:00', 'pending', null);

        self::assertSame([
            [null, 4, null, 'Jan K.', 'Do moderacji', '2026-11-11 11:00:00', self::PRODUCT, $newer],
            [null, 4, 'Wygodne buty', 'Jan K.', 'Opublikowana', '2026-11-10 11:00:00', self::PRODUCT, $older],
        ], $this->rows(new ReviewExportQuery()), 'a product Catalog does not know has no name');
    }

    public function testTheStatusFilterApplies(): void
    {
        $pending = $this->review('2026-11-10 10:00:00+00:00', 'pending');
        $approved = $this->review('2026-11-11 10:00:00+00:00', 'approved');
        $rejected = $this->review('2026-11-12 10:00:00+00:00', 'rejected');

        self::assertSame([$rejected, $approved, $pending], $this->ids(new ReviewExportQuery()));
        self::assertSame([$pending], $this->ids(new ReviewExportQuery('pending')));
        self::assertSame([$approved], $this->ids(new ReviewExportQuery('approved')));
        self::assertSame([$rejected], $this->ids(new ReviewExportQuery('rejected')));
    }

    public function testTheProductFilterAppliesWithTheStatusAndInAnyCase(): void
    {
        $other = '0193a1b2-0000-7000-8000-0000000000ff';
        $approved = $this->review('2026-11-10 10:00:00+00:00', 'approved');
        $pending = $this->review('2026-11-11 10:00:00+00:00', 'pending');
        $this->review('2026-11-12 10:00:00+00:00', 'approved', product: $other);

        self::assertSame([$pending, $approved], $this->ids(new ReviewExportQuery(productId: strtoupper(self::PRODUCT))));
        self::assertSame([$approved], $this->ids(new ReviewExportQuery('approved', self::PRODUCT)));
        self::assertSame(['Status: Opublikowane', 'Produkt: usunięty'], $this->source->describe(new ReviewExportQuery('approved', self::PRODUCT)));
    }

    public function testAReviewWrittenAfterTheStartIsNotExportedAndAnEditedOneOnce(): void
    {
        $a = $this->review('2026-11-01 10:00:00+00:00', 'approved');
        $b = $this->review('2026-11-02 10:00:00+00:00', 'approved');
        $c = $this->review('2026-11-03 10:00:00+00:00', 'approved');
        $this->review('2026-12-01 12:00:01+00:00', 'pending');
        $filters = new ReviewExportQuery();
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);

        $page = $this->source->page($filters, null, $startedAt, 2);
        self::assertSame([$c, $b], array_column($page->rows, 7));
        self::assertFalse($page->ended);
        $this->review('2026-12-01 12:30:00+00:00', 'pending');
        // An edit moves the review to the top of the list, but not in the export.
        $this->connection->update('review_product_review', ['status' => 'pending', 'submitted_at' => '2026-12-01 12:40:00+00:00', 'moderated_at' => null, 'moderated_by' => null], ['id' => $b]);
        $rest = $this->source->page($filters, $page->cursor, $startedAt, 2);

        self::assertSame([$a], array_column($rest->rows, 7));
        self::assertTrue($rest->ended);
        self::assertSame($rest->cursor, $this->source->page($filters, $rest->cursor, $startedAt, 2)->cursor, 'the end stays the end');
    }

    public function testAPageOfMoreProductsThanOneQueryOfCatalogTakes(): void
    {
        $count = GetProductLabels::MAX_PRODUCTS + 1;
        for ($i = 0; $i < $count; ++$i) {
            $this->review(\sprintf('2026-11-10 10:%02d:%02d+00:00', intdiv($i, 60), $i % 60), 'approved', null, Uuid::v4()->toRfc4122());
        }

        $page = $this->source->page(new ReviewExportQuery(), null, new \DateTimeImmutable(self::STARTED_AT), 500);

        self::assertCount($count, $page->rows);
        self::assertTrue($page->ended);
    }

    public function testTheFiltersAreDescribedInPolish(): void
    {
        self::assertSame([], $this->source->describe(new ReviewExportQuery()));
        self::assertSame(['Status: Do moderacji'], $this->source->describe(new ReviewExportQuery('pending')));
        self::assertSame(['Status: Odrzucone'], $this->source->describe(new ReviewExportQuery('rejected')));
    }

    /**
     * A review first written at the moment, of another customer each.
     *
     * @return string the review id
     */
    private function review(string $writtenAt, string $status, ?string $body = null, string $product = self::PRODUCT): string
    {
        $moment = new \DateTimeImmutable($writtenAt);
        $id = UuidV7::generate($moment);
        $decided = 'pending' !== $status;
        $this->connection->insert('review_product_review', [
            'id' => $id,
            'product_id' => $product,
            'customer_id' => 'customer-'.$id,
            'author_name' => 'Jan K.',
            'rating' => 4,
            'body' => $body,
            'status' => $status,
            'submitted_at' => $writtenAt,
            'moderated_at' => $decided ? $writtenAt : null,
            'moderated_by' => $decided ? 'staff-1' : null,
            'version' => $decided ? 2 : 1,
        ]);

        return $id;
    }

    /**
     * @return list<mixed> the ids of the reviews of every page, in their order
     */
    private function ids(ReviewExportQuery $filters): array
    {
        return array_column($this->rows($filters, 1), 7);
    }

    /**
     * @return list<list<mixed>> the rows of every page
     */
    private function rows(ReviewExportQuery $filters, int $limit = 10): array
    {
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);
        $page = $this->source->page($filters, null, $startedAt, max(1, $limit));
        $rows = $page->rows;
        for ($pages = 1; !$page->ended; ++$pages) {
            self::assertLessThan(20, $pages, 'the export ends');
            $page = $this->source->page($filters, $page->cursor, $startedAt, max(1, $limit));
            $rows = [...$rows, ...$page->rows];
        }

        return $rows;
    }
}
