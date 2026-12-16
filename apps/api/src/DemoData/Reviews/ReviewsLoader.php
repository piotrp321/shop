<?php

declare(strict_types=1);

namespace App\DemoData\Reviews;

use App\DemoData\Accounts\AccountGenerator;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Copy\CopyWriter;
use App\DemoData\Copy\Sql;
use App\DemoData\Identity\StaffPlan;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\Connection;

/**
 * Step 10 of the generator (docs/features/reviews/spec.md, D10): the reviews of the generated orders as one pass of SQL
 * over the loaded orders, after every part of them. A pair of a customer and a product of a generated order of the
 * customer (not of a guest) delivered an hour or more before the anchor gets a review with the share PICK, so a product
 * bought often has more reviews. Each draw is a slice of md5 of the seed, the customer and the product, so the reviews
 * do not depend on the processes or the order of the rows:
 * - the rating 5 to 1 with the shares of RATING_SHARES, a text with the share TEXT_SHARE (an opening of its rating and,
 *   for half of them, a detail of its rating, fixtures/demo-data/reviews.yaml), the status of STATUS_SHARES;
 * - written 1 hour to 21 days after the first delivery of the product to the customer, moderated 10 minutes to 2 days
 *   later by an administrator of the generated staff (a waiting review is not moderated), never after the anchor;
 * - signed with the first name and the initial of the last name of the buyer of that order (the rule of the signature
 *   of ProductReview::authorNameOf, which a test compares).
 * Then the ratings of every product with a published review are counted again from its published reviews, so they are
 * only of the published ones. A pair that has a review already gets no other, so a second run adds nothing. Nothing else
 * is written: no event (the search index is rebuilt at the end of the generator).
 *
 * Tables written: review_product_review, review_product_rating.
 */
final readonly class ReviewsLoader
{
    public const float PICK = 0.20;
    public const float TEXT_SHARE = 0.60;
    /** The shares of the ratings 5 to 1. */
    public const array RATING_SHARES = [5 => 0.55, 4 => 0.25, 3 => 0.10, 2 => 0.06, 1 => 0.04];
    public const array STATUS_SHARES = ['approved' => 0.95, 'pending' => 0.04, 'rejected' => 0.01];

    public function __construct(
        private Connection $connection,
        private CopyWriter $copy,
        private ReviewTexts $texts,
        private PersonDictionaries $people,
    ) {
    }

    /**
     * @return array{reviews: int, products: int} the reviews written and the products with ratings
     */
    public function load(RunContext $context): array
    {
        $openings = $details = ['ratings' => [], 'texts' => []];
        foreach ($this->texts->byRating() as $rating => $texts) {
            foreach ($texts['openings'] as $text) {
                $openings['ratings'][] = (string) $rating;
                $openings['texts'][] = $text;
            }
            foreach ($texts['details'] as $text) {
                $details['ratings'][] = (string) $rating;
                $details['texts'][] = $text;
            }
        }
        $accounts = new AccountGenerator($context->namespace, $this->people);
        $moderators = array_map($accounts->staffId(...), $accounts->plan()->numbersWith($context->profile->staff, [StaffPlan::MODERATE_REVIEWS]));
        if ([] === $moderators) {
            throw new \InvalidArgumentException('The profile has no staff member with the permission to moderate the reviews.');
        }
        $parameters = [
            'orders' => $context->profile->orders,
            'seed' => $context->namespace,
            'anchor' => $context->anchor->format(\DateTimeInterface::ATOM),
            'openingRatings' => Sql::textArray($openings['ratings']),
            'openings' => Sql::textArray($openings['texts']),
            'detailRatings' => Sql::textArray($details['ratings']),
            'details' => Sql::textArray($details['texts']),
            'moderators' => Sql::textArray($moderators),
        ];

        return $this->connection->transactional(function () use ($parameters): array {
            $this->copy->relaxDurability();
            foreach (['ordering_order', 'ordering_order_line', 'review_product_review'] as $table) {
                $this->connection->executeStatement('ANALYZE '.$table);
            }
            $reviews = (int) $this->connection->executeStatement(self::reviews(), $parameters);
            $products = (int) $this->connection->executeStatement(self::ratings());

            return ['reviews' => $reviews, 'products' => $products];
        });
    }

    /**
     * A fraction in [0, 1) of 8 hexadecimal digits of a hash, from the position (1-based).
     */
    private static function fraction(string $hash, int $position): string
    {
        return \sprintf("(CAST(CAST('x' || substr(%s, %d, 8) AS bit(32)) AS bigint) / 4294967296.0)", $hash, $position);
    }

    private static function reviews(): string
    {
        // The last rating (1) takes the rest of the fraction.
        $ratingCase = 'CASE';
        $threshold = 0.0;
        foreach (\array_slice(self::RATING_SHARES, 0, -1, true) as $rating => $share) {
            $threshold += $share;
            $ratingCase .= \sprintf(' WHEN %s < %F THEN %d', self::fraction('h.h1', 9), $threshold, $rating);
        }
        $ratingCase .= ' ELSE 1 END';
        $approved = self::STATUS_SHARES['approved'];
        $pending = $approved + self::STATUS_SHARES['pending'];

        return \sprintf(
            <<<'SQL'
                WITH staff AS (
                    -- Outside the brackets of a subscript: DBAL does not bind a parameter between [ and ].
                    SELECT CAST(:moderators AS text[]) AS ids
                ), openings AS (
                    SELECT CAST(rating AS int) AS rating, array_agg(text ORDER BY n) AS texts
                    FROM unnest(CAST(:openingRatings AS text[]), CAST(:openings AS text[])) WITH ORDINALITY AS t(rating, text, n) GROUP BY rating
                ), details AS (
                    SELECT CAST(rating AS int) AS rating, array_agg(text ORDER BY n) AS texts
                    FROM unnest(CAST(:detailRatings AS text[]), CAST(:details AS text[])) WITH ORDINALITY AS t(rating, text, n) GROUP BY rating
                ), pairs AS (
                    SELECT DISTINCT ON (o.customer_id, l.product_id) o.customer_id, l.product_id, o.delivered_at, o.full_name
                    FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id
                    WHERE %1$s AND o.demo AND o.owner_type = 'customer' AND o.customer_id IS NOT NULL
                      AND o.delivered_at <= CAST(:anchor AS timestamptz) - interval '1 hour'
                    ORDER BY o.customer_id, l.product_id, o.delivered_at, o.id
                ), hashed AS (
                    SELECT p.*, h1, md5(h1) AS h2, md5(md5(h1)) AS h3
                    FROM pairs p, md5(CAST(:seed AS text) || ':review:' || p.customer_id || ':' || p.product_id::text) AS h1
                ), drawn AS (
                    SELECT h.*, %2$s AS rating,
                           CASE WHEN %3$s < %4$F THEN 'approved' WHEN %3$s < %5$F THEN 'pending' ELSE 'rejected' END AS status,
                           date_trunc('second', least(h.delivered_at + make_interval(secs => 3600 + floor(%6$s * 20 * 86400)), CAST(:anchor AS timestamptz) - interval '1 hour')) AS submitted_at,
                           regexp_split_to_array(btrim(h.full_name), '\s+') AS words
                    FROM hashed h
                    WHERE %7$s < %8$F
                )
                INSERT INTO review_product_review (id, product_id, customer_id, author_name, rating, body, status, submitted_at, moderated_at, moderated_by, version)
                SELECT %9$s,
                       d.product_id, d.customer_id,
                       CASE WHEN cardinality(d.words) = 1 THEN left(d.words[1], 50)
                            ELSE left(d.words[1], 50) || ' ' || upper(left(d.words[cardinality(d.words)], 1)) || '.' END,
                       d.rating,
                       CASE WHEN %10$s < %11$F THEN
                           op.texts[1 + floor(%12$s * cardinality(op.texts))::int]
                           || CASE WHEN %13$s < 0.5 THEN ' ' || de.texts[1 + floor(%14$s * cardinality(de.texts))::int] ELSE '' END
                       END,
                       d.status, d.submitted_at,
                       CASE WHEN d.status = 'pending' THEN NULL ELSE date_trunc('second', least(d.submitted_at + make_interval(secs => 600 + floor(%15$s * 2 * 86400)), CAST(:anchor AS timestamptz))) END,
                       CASE WHEN d.status = 'pending' THEN NULL ELSE (SELECT s.ids[1 + floor(%16$s * cardinality(s.ids))::int] FROM staff s) END,
                       CASE WHEN d.status = 'pending' THEN 1 ELSE 2 END
                FROM drawn d
                JOIN openings op ON op.rating = d.rating
                JOIN details de ON de.rating = d.rating
                ON CONFLICT (product_id, customer_id) DO NOTHING
                SQL,
            Sql::GENERATED_ORDER,
            $ratingCase,
            self::fraction('h.h1', 25),
            $approved,
            $pending,
            self::fraction('h.h2', 25),
            self::fraction('h.h1', 1),
            self::PICK,
            Sql::uuidV7('d.submitted_at', 'd.h3'),
            self::fraction('d.h1', 17),
            self::TEXT_SHARE,
            self::fraction('d.h2', 1),
            self::fraction('d.h2', 9),
            self::fraction('d.h2', 17),
            self::fraction('d.h3', 9),
            self::fraction('d.h3', 17),
        );
    }

    /**
     * The ratings of every product with a published review, counted from its published reviews.
     */
    private static function ratings(): string
    {
        return <<<'SQL'
            INSERT INTO review_product_rating (product_id, stars_1, stars_2, stars_3, stars_4, stars_5)
            SELECT product_id, count(*) FILTER (WHERE rating = 1), count(*) FILTER (WHERE rating = 2), count(*) FILTER (WHERE rating = 3),
                   count(*) FILTER (WHERE rating = 4), count(*) FILTER (WHERE rating = 5)
            FROM review_product_review WHERE status = 'approved' GROUP BY product_id
            ON CONFLICT (product_id) DO UPDATE SET stars_1 = EXCLUDED.stars_1, stars_2 = EXCLUDED.stars_2, stars_3 = EXCLUDED.stars_3,
                stars_4 = EXCLUDED.stars_4, stars_5 = EXCLUDED.stars_5
            SQL;
    }
}
