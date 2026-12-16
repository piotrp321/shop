<?php

declare(strict_types=1);

namespace App\Tests\Integration\Review\Persistence;

use App\Review\Domain\ReviewStatus;
use App\Review\Infrastructure\Persistence\Doctrine\DbalReviewReader;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use App\Tests\Support\PlannerStatistics;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The reviews of one product in the panel on 100 000 reviews of 10 000 products, with the plan the planner chooses on its
 * own statistics: the page and the count read review_product_review_product_submitted_idx, the table is not scanned.
 *
 * The reviews are in a temporary copy of review_product_review (its definition with its indexes) for the connection of the
 * test, so the rollback leaves no garbage in the table of the test database.
 */
final class ReviewsOfAProductPlanTest extends KernelTestCase
{
    private const string PRODUCT = '0195f3a0-0000-7000-8000-000000000007';

    public function testThePageAndTheCountOfTheReviewsOfAProductReadTheIndexOfTheProduct(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $connection = $entityManager->getConnection();
        $connection->executeStatement('CREATE TEMP TABLE review_product_review (LIKE public.review_product_review INCLUDING ALL)');
        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO review_product_review (id, product_id, customer_id, author_name, rating, body, status, submitted_at, version)
                SELECT gen_random_uuid(),
                       ('0195f3a0-0000-7000-8000-'||lpad((n % 10000)::text, 12, '0'))::uuid,
                       'customer-'||n, 'Anna N.', 1 + n % 5, NULL, 'pending',
                       timestamptz '2026-01-01 00:00:00+00' + n * interval '1 minute', 1
                FROM generate_series(1, 100000) AS n
                SQL,
        );
        PlannerStatistics::analyze($connection, 'review_product_review');
        $index = $connection->fetchOne("SELECT indexname FROM pg_indexes WHERE tablename = 'review_product_review' AND schemaname LIKE 'pg_temp%' AND indexdef LIKE '%(product_id, submitted_at, id)%'");
        self::assertIsString($index);
        $recording = RecordingConnection::like($connection);
        $reader = new DbalReviewReader($recording, new BoundedCounter($recording));

        foreach (['any status' => null, 'pending' => ReviewStatus::Pending] as $label => $status) {
            $page = $reader->page($status, null, 26, self::PRODUCT);
            $pagePlan = $recording->planOfTheLastQuery($connection, false);
            $count = $reader->count($status, 10_000, self::PRODUCT);
            $countPlan = $recording->planOfTheLastQuery($connection, false);

            self::assertCount(10, $page, $label);
            self::assertSame([10, false], [$count->value, $count->capped], $label);
            foreach (['page' => $pagePlan, 'count' => $countPlan] as $kind => $plan) {
                self::assertStringContainsString($index, $plan, $label.' '.$kind."\n".$plan);
                self::assertDoesNotMatchRegularExpression('/Seq Scan on review_product_review/', $plan, $label.' '.$kind."\n".$plan);
            }
        }
    }
}
