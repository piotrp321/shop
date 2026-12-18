<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Copy\Sql;
use App\DemoData\Reviews\ReviewsLoader;
use App\Review\Domain\ProductReview;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The reviews step of the generator (demo-data:reviews; docs/features/reviews/spec.md, D10) with the profile small, on
 * shop_test in the transaction of the test, after the steps of the catalog, the prices and the orders: reviews of the
 * pairs of a customer and a product of a delivered generated order, in the shares of the owner, signed by the rule of
 * the shop, and ratings counted only from the published reviews.
 */
final class ReviewStepTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    protected function setUp(): void
    {
        foreach (['ordering_order', 'review_product_review', 'review_product_rating'] as $table) {
            self::assertSame(0, $this->int($this->connection()->fetchOne('SELECT count(*) FROM '.$table)), 'shop_test has rows in '.$table.' that are not the ones of this test.');
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        gc_collect_cycles();
        gc_mem_caches();
    }

    #[\PHPUnit\Framework\Attributes\Group('demo-data-smoke')]
    public function testTheReviewsOfDeliveredPairsInTheSharesOfTheOwnerWithRatingsOfThePublishedOnes(): void
    {
        $this->generatedSteps();
        $messages = $this->int($this->connection()->fetchOne('SELECT count(*) FROM messenger_messages'));
        $this->orderSteps();
        $connection = $this->connection();

        $pairs = $this->int($connection->fetchOne("SELECT count(*) FROM (SELECT DISTINCT o.customer_id, l.product_id FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id WHERE o.owner_type = 'customer' AND o.delivered_at <= CAST(? AS timestamptz) - interval '1 hour') p", [self::ANCHOR]));
        $reviews = $this->int($connection->fetchOne('SELECT count(*) FROM review_product_review'));
        // Enough reviews in the profile of the test for the shares below (882 with baskets of 1.6 lines on average).
        self::assertGreaterThan(850, $reviews);
        self::assertEqualsWithDelta(ReviewsLoader::PICK, $reviews / $pairs, 0.02);

        // Each review is of a pair of a delivered order of its customer, written after the delivery and by the anchor.
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM review_product_review r WHERE NOT EXISTS (
                 SELECT 1 FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id
                 WHERE o.customer_id = r.customer_id AND l.product_id = r.product_id AND o.owner_type = 'customer' AND o.delivered_at < r.submitted_at)
             OR r.submitted_at > CAST(:anchor AS timestamptz) OR r.moderated_at > CAST(:anchor AS timestamptz) OR r.moderated_at < r.submitted_at",
            ['anchor' => self::ANCHOR],
        )));
        // A waiting review is not moderated, a decided one is, by an administrator, with the version of the decision.
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM review_product_review WHERE (status = 'pending') <> (moderated_at IS NULL) OR (status = 'pending') <> (moderated_by IS NULL)
             OR version <> CASE status WHEN 'pending' THEN 1 ELSE 2 END",
        )));

        // A share drawn for each review is within 3 standard deviations of its target for the number of reviews: a fixed
        // tolerance passes or fails by the luck of the seed when the size of the profile changes.
        $tolerance = static fn (float $share): float => 3 * sqrt($share * (1 - $share) / $reviews);
        $shares = static fn (string $column): array => array_map(
            static fn (mixed $count): float => Sql::int($count) / $reviews,
            $connection->fetchAllKeyValue('SELECT '.$column.', count(*) FROM review_product_review GROUP BY 1'),
        );
        foreach (ReviewsLoader::RATING_SHARES as $rating => $share) {
            self::assertEqualsWithDelta($share, $shares('rating')[$rating] ?? 0.0, $tolerance($share), 'rating '.$rating);
        }
        foreach (ReviewsLoader::STATUS_SHARES as $status => $share) {
            self::assertEqualsWithDelta($share, $shares('status')[$status] ?? 0.0, $tolerance($share), $status);
        }
        self::assertGreaterThan(0.0, $shares('status')['rejected'] ?? 0.0);
        $withText = $this->int($connection->fetchOne('SELECT count(*) FROM review_product_review WHERE body IS NOT NULL'));
        self::assertEqualsWithDelta(ReviewsLoader::TEXT_SHARE, $withText / $reviews, $tolerance(ReviewsLoader::TEXT_SHARE));
        // The texts fit the rating: a text of the 1 star is never one of the 5 stars.
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM review_product_review WHERE rating = 5 AND body LIKE 'Zdecydowanie nie polecam%'")));
        self::assertGreaterThan(20, $this->int($connection->fetchOne('SELECT count(DISTINCT body) FROM review_product_review WHERE rating = 5')));

        // The signature of the buyer by the rule of the shop.
        $signed = $connection->fetchAllAssociative(
            "SELECT DISTINCT ON (r.id) r.author_name, o.full_name FROM review_product_review r
             JOIN ordering_order o ON o.customer_id = r.customer_id AND o.owner_type = 'customer'
             JOIN ordering_order_line l ON l.order_id = o.id AND l.product_id = r.product_id
             ORDER BY r.id, o.delivered_at, o.id LIMIT 200",
        );
        self::assertCount(200, $signed);
        foreach ($signed as $row) {
            self::assertSame(ProductReview::authorNameOf($this->text($row['full_name'])), $row['author_name']);
        }

        // The ratings are the counts of the published reviews, and every product with one has its row.
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM (SELECT product_id, count(*) FILTER (WHERE rating = 1) AS s1, count(*) FILTER (WHERE rating = 2) AS s2, count(*) FILTER (WHERE rating = 3) AS s3, count(*) FILTER (WHERE rating = 4) AS s4, count(*) FILTER (WHERE rating = 5) AS s5
                 FROM review_product_review WHERE status = 'approved' GROUP BY product_id) a
             FULL JOIN review_product_rating g USING (product_id)
             WHERE a.product_id IS NULL OR g.product_id IS NULL OR (a.s1, a.s2, a.s3, a.s4, a.s5) <> (g.stars_1, g.stars_2, g.stars_3, g.stars_4, g.stars_5)",
        )));
        // A product bought often has more reviews.
        self::assertGreaterThan(1, $this->int($connection->fetchOne('SELECT max(c) FROM (SELECT count(*) AS c FROM review_product_review GROUP BY product_id) t')));
        // No event.
        self::assertSame($messages, $this->int($connection->fetchOne('SELECT count(*) FROM messenger_messages')));

        // Run again: nothing more, the same ratings.
        $ratings = $connection->fetchAllNumeric('SELECT * FROM review_product_rating ORDER BY product_id');
        $this->succeeds('demo-data:reviews');
        self::assertSame($reviews, $this->int($connection->fetchOne('SELECT count(*) FROM review_product_review')));
        self::assertSame($ratings, $connection->fetchAllNumeric('SELECT * FROM review_product_rating ORDER BY product_id'));
    }
}
