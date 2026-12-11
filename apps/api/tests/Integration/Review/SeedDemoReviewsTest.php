<?php

declare(strict_types=1);

namespace App\Tests\Integration\Review;

use App\Review\Application\Port\ReviewsReset;
use App\Review\Infrastructure\Demo\DbalReviewsReset;
use App\Review\UI\Console\SeedDemoReviewsCommand;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * review:seed-demo on shop_test (rolled back after the test): the reviews and the ratings go, and prod refuses without
 * --force-reset.
 */
final class SeedDemoReviewsTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $product = '0193a1b2-0000-7000-8000-000000000001';
        $connection->executeStatement(
            "INSERT INTO review_product_review (id, product_id, customer_id, author_name, rating, body, status, submitted_at, moderated_at, moderated_by, version)
             VALUES ('0193a1b2-0000-7000-8000-0000000000aa', ?, 'customer-1', 'Jan K.', 5, NULL, 'approved', now(), now(), 'staff-1', 2)",
            [$product],
        );
        $connection->executeStatement('INSERT INTO review_product_rating (product_id, stars_5) VALUES (?, 1)', [$product]);
    }

    public function testProdRefusesWithoutForceResetAndRemovesTheReviewsAndRatingsWithIt(): void
    {
        $tester = $this->tester('prod');

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('--force-reset', $tester->getDisplay());
        self::assertSame(2, $this->rows());

        self::assertSame(Command::SUCCESS, $tester->execute(['--force-reset' => true]), $tester->getDisplay());
        self::assertStringContainsString('reviews removed', $tester->getDisplay());
        self::assertSame(0, $this->rows());
    }

    private function tester(string $environment): CommandTester
    {
        $reset = self::getContainer()->get(DbalReviewsReset::class);
        self::assertInstanceOf(ReviewsReset::class, $reset);
        $application = new Application();
        $application->addCommand(new SeedDemoReviewsCommand($reset, $environment));

        return new CommandTester($application->find('review:seed-demo'));
    }

    private function rows(): int
    {
        $rows = $this->connection->fetchOne('SELECT (SELECT count(*) FROM review_product_review) + (SELECT count(*) FROM review_product_rating)');
        self::assertIsInt($rows);

        return $rows;
    }
}
