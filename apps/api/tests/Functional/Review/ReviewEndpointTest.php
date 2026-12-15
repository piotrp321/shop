<?php

declare(strict_types=1);

namespace App\Tests\Functional\Review;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\MarkOrderPaid;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Functional\Ordering\BackofficeOrderEndpointTestTrait;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\PickingPlans;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The reviews of products (docs/features/reviews/spec.md): who may write one, the write that always waits for
 * moderation, the moderation on the list of the panel with its version, the published reviews and ratings of the
 * store, the roles, the validation and the rate limit. On shop_test, rolled back after each test.
 */
final class ReviewEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;

    private const string OTHER_CUSTOMER = '0b0f6c0e-2f43-4c8a-9d4e-7a1b2c3d4e5f';
    private const string UNKNOWN_REVIEW = '0199a0b0-0000-7000-8000-000000000999';
    private const string NOT_ALLOWED = 'tag:piotrp321.github.io,2026:shop/problems/review-not-allowed';
    private const string MODIFIED = 'tag:piotrp321.github.io,2026:shop/problems/review-modified-concurrently';
    private const string TRANSITION = 'tag:piotrp321.github.io,2026:shop/problems/review-transition-not-allowed';
    /** The limit of `when@test` (config/packages/rate_limiter.yaml). */
    private const int LIMIT = 5;

    public function testACustomerWithoutTheProductDeliveredMayNotReviewIt(): void
    {
        [, $productId] = OrderingFixture::variant($this->connection, 10_000, 5);

        self::assertSame(['eligible' => false, 'review' => null], $this->getJson($this->own($productId), TestTokenFactory::customer()));
        $this->assertPrivateAndNotStored();

        $problem = $this->putJson($this->own($productId), ['rating' => 5], TestTokenFactory::customer());

        $this->assertShopConflict(self::NOT_ALLOWED, 'Opinię może wystawić klient, któremu dostarczono ten produkt.', $problem);
        self::assertSame(0, $this->reviews());
    }

    public function testOnlyACustomerWithTheProductDeliveredMayReviewIt(): void
    {
        $productId = $this->deliveredProduct();

        $this->putJson($this->own($productId), ['rating' => 5], TestTokenFactory::customer(['sub' => self::OTHER_CUSTOMER]));
        self::assertResponseStatusCodeSame(409);
        $this->putJson($this->own($productId), ['rating' => 5], null);
        self::assertResponseStatusCodeSame(401);
        $this->putJson($this->own($productId), ['rating' => 5], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->reviews());
    }

    public function testAWriteWaitsForModerationAndTheStoreShowsOnlyAPublishedReview(): void
    {
        $productId = $this->deliveredProduct();
        self::assertSame(['eligible' => true, 'review' => null], $this->getJson($this->own($productId), TestTokenFactory::customer()));

        $written = $this->putJson($this->own($productId), ['rating' => 4, 'body' => "  Wygodne.\nPolecam!  "], TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(201);
        $this->assertPrivateAndNotStored();
        self::assertSame(['rating', 'body', 'status', 'submittedAt'], array_keys($written));
        self::assertSame([4, "Wygodne.\nPolecam!", 'pending'], [$written['rating'], $written['body'], $written['status']]);
        self::assertUtc($written['submittedAt']);
        self::assertSame(['eligible' => true, 'review' => $written], $this->getJson($this->own($productId), TestTokenFactory::customer()));
        self::assertSame(0, $this->published($productId)['summary']['count']);

        $listed = $this->pendingReviewOf($productId);
        self::assertSame(['Jan K.', 4, "Wygodne.\nPolecam!", 'pending', 1], [$listed['authorName'], $listed['rating'], $listed['body'], $listed['status'], $listed['version']]);
        self::assertIsString($listed['productName']);
        self::assertNull($listed['productImage'], 'a product without images');
        self::assertMatchesSchema('BackofficeReview', $listed);

        $id = $this->pendingReviewIdOf($productId);
        $this->postJson($this->decision($id, 'approval'), ['expectedVersion' => 1], self::staff([DefaultStaffRoles::MARKETING]));

        self::assertResponseStatusCodeSame(204);
        $this->assertPrivateAndNotStored();
        $reviews = $this->published($productId);
        self::assertSame(['average' => 4, 'count' => 1], array_intersect_key($reviews['summary'], ['average' => 0, 'count' => 0]));
        self::assertSame(['rating' => 4, 'count' => 1, 'percent' => 100], $reviews['summary']['stars'][1]);
        self::assertSame(['id' => $id, 'authorName' => 'Jan K.', 'rating' => 4, 'body' => "Wygodne.\nPolecam!", 'verifiedPurchase' => true], array_diff_key($reviews['items'][0], ['publishedAt' => 0]));
        self::assertUtc($reviews['items'][0]['publishedAt']);
        self::assertSame('approved', $this->ownStatus($productId));
    }

    public function testAChangeOfAPublishedReviewTakesItOutOfTheStoreUntilItIsApprovedAgain(): void
    {
        $productId = $this->deliveredProduct();
        $this->putJson($this->own($productId), ['rating' => 5, 'body' => 'Super.'], TestTokenFactory::customer());
        $id = $this->pendingReviewIdOf($productId);
        $this->postJson($this->decision($id, 'approval'), ['expectedVersion' => 1], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertSame(1, $this->published($productId)['summary']['count']);

        $changed = $this->putJson($this->own($productId), ['rating' => 2, 'body' => null], TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(200);
        self::assertSame([2, null, 'pending'], [$changed['rating'], $changed['body'], $changed['status']]);
        self::assertSame(['average' => null, 'count' => 0], array_intersect_key($this->published($productId)['summary'], ['average' => 0, 'count' => 0]));
        self::assertSame(1, $this->reviews(), 'one review of a product per customer');
        self::assertSame([0, 0, 0, 0, 0], $this->stars($productId));

        $this->postJson($this->decision($id, 'approval'), ['expectedVersion' => 3], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(204);
        self::assertSame([0, 1, 0, 0, 0], $this->stars($productId));
    }

    public function testModeratorsAreToldOncePerEntryIntoTheModerationQueue(): void
    {
        $productId = $this->deliveredProduct();
        $this->putJson($this->own($productId), ['rating' => 5, 'body' => 'Super.'], TestTokenFactory::customer());
        $id = $this->pendingReviewIdOf($productId);
        $this->putJson($this->own($productId), ['rating' => 4, 'body' => 'Dobre.'], TestTokenFactory::customer());
        self::assertSame(1, $this->notificationsOf($id), 'a change of a waiting review is the same entry of the queue');

        $this->postJson($this->decision($id, 'approval'), ['expectedVersion' => 2], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(204);
        $this->putJson($this->own($productId), ['rating' => 2, 'body' => null], TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $this->notificationsOf($id), 'back in the queue after a moderation');
    }

    private function notificationsOf(string $reviewId): int
    {
        $count = $this->connection->fetchOne("SELECT count(*) FROM backoffice_notification WHERE type = 'review_pending' AND subject_id = ?", [$reviewId]);
        \assert(\is_int($count) || \is_string($count));

        return (int) $count;
    }

    public function testAModeratorDecidesOnTheVersionTheySawAndNeverTwice(): void
    {
        $productId = $this->deliveredProduct();
        $this->putJson($this->own($productId), ['rating' => 3], TestTokenFactory::customer());
        $id = $this->pendingReviewIdOf($productId);

        $this->postJson($this->decision($id, 'approval'), ['expectedVersion' => 1], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        $this->assertReviewConflict(self::MODIFIED, 'Opinia została w międzyczasie zmieniona. Odśwież widok.', $this->postJson($this->decision($id, 'approval'), ['expectedVersion' => 1], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        $this->assertReviewConflict(self::TRANSITION, 'Ta opinia jest już opublikowana.', $this->postJson($this->decision($id, 'approval'), ['expectedVersion' => 2], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        self::assertSame([0, 0, 1, 0, 0], $this->stars($productId));

        $this->postJson($this->decision($id, 'rejection'), ['expectedVersion' => 2], self::staff([DefaultStaffRoles::MARKETING]));

        self::assertResponseStatusCodeSame(204);
        self::assertSame([0, 0, 0, 0, 0], $this->stars($productId));
        self::assertSame(0, $this->published($productId)['summary']['count']);
        self::assertSame('rejected', $this->ownStatus($productId));
        $this->assertReviewConflict(self::TRANSITION, 'Ta opinia jest już odrzucona.', $this->postJson($this->decision($id, 'rejection'), ['expectedVersion' => 3], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        self::assertSame(TestTokenFactory::STAFF_ID, $this->connection->fetchOne('SELECT moderated_by FROM review_product_review WHERE id = ?', [$id]), 'the decision keeps who made it');
    }

    public function testAnUnknownReviewOrIdIsNotFound(): void
    {
        $this->postJson($this->decision(self::UNKNOWN_REVIEW, 'approval'), ['expectedVersion' => 1], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(404);
        $this->postJson($this->decision('R-1', 'rejection'), ['expectedVersion' => 1], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(404);
        $this->getJson('/api/v1/products/R-1/reviews', null);
        self::assertResponseStatusCodeSame(404);
        $this->getJson($this->own('R-1'), TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function rolesWithoutModeration(): iterable
    {
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE]];
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE]];
        yield 'no role' => [[]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesWithoutModeration')]
    public function testOnlyAdministratorsAndMarketingModerate(array $roles): void
    {
        $productId = $this->deliveredProduct();
        $this->putJson($this->own($productId), ['rating' => 3], TestTokenFactory::customer());
        $id = $this->pendingReviewIdOf($productId);

        $this->getJson('/api/v1/admin/reviews', self::staff($roles));
        self::assertResponseStatusCodeSame(403);
        $this->getJson('/api/v1/admin/reviews/summary', self::staff($roles));
        self::assertResponseStatusCodeSame(403);
        // The role is checked before the body.
        $this->postJson($this->decision($id, 'approval'), '{', self::staff($roles));
        self::assertResponseStatusCodeSame(403);
        $this->getJson('/api/v1/admin/reviews', TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(401);
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM review_product_review WHERE id = ?', [$id]));
    }

    public function testTheListOfThePanelShowsTheThumbnailOfTheProduct(): void
    {
        $productId = $this->deliveredProduct();
        $this->connection->executeStatement(
            'UPDATE catalog_product SET images = CAST(? AS jsonb) WHERE id = ?',
            [json_encode([['key' => 'originals/'.hash('sha256', 'main').'.jpg', 'alt' => 'Namiot na łące'], ['key' => 'originals/'.hash('sha256', 'second').'.jpg', 'alt' => 'Wnętrze']], \JSON_THROW_ON_ERROR), $productId],
        );
        $this->putJson($this->own($productId), ['rating' => 5], TestTokenFactory::customer());

        $listed = $this->pendingReviewOf($productId);

        self::assertIsArray($listed['productImage']);
        self::assertSame(['Namiot na łące', 'thumbnail'], [$listed['productImage']['alt'], $listed['productImage']['size']]);
        self::assertIsArray($listed['productImage']['variants']);
        self::assertNotSame([], $listed['productImage']['variants']);
        self::assertMatchesSchema('BackofficeReview', $listed);
    }

    public function testTheSummaryOfThePanelSumsThePublishedRatingsOfAllProducts(): void
    {
        $empty = $this->getJson('/api/v1/admin/reviews/summary', self::staff([DefaultStaffRoles::MARKETING]));

        self::assertResponseIsSuccessful();
        $this->assertPrivateAndNotStored();
        self::assertSame(['average' => null, 'count' => 0], array_intersect_key($empty, ['average' => 0, 'count' => 0]));
        self::assertMatchesSchema('RatingSummary', $empty);

        // Two products: 5★ ×3 and 4★ ×1, then 1★ ×1 and 5★ ×1 (a row may hold zeros after a rejection).
        foreach ([[0, 0, 0, 1, 3], [1, 0, 0, 0, 1], [0, 0, 0, 0, 0]] as $stars) {
            $this->connection->executeStatement(
                'INSERT INTO review_product_rating (product_id, stars_1, stars_2, stars_3, stars_4, stars_5) VALUES (?, ?, ?, ?, ?, ?)',
                [Uuid::v7()->toRfc4122(), ...$stars],
            );
        }

        $summary = $this->getJson('/api/v1/admin/reviews/summary', self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame(['average' => 4.2, 'count' => 6], array_intersect_key($summary, ['average' => 0, 'count' => 0]));
        self::assertSame([
            ['rating' => 5, 'count' => 4, 'percent' => 67],
            ['rating' => 4, 'count' => 1, 'percent' => 17],
            ['rating' => 3, 'count' => 0, 'percent' => 0],
            ['rating' => 2, 'count' => 0, 'percent' => 0],
            ['rating' => 1, 'count' => 1, 'percent' => 17],
        ], $summary['stars']);
        self::assertMatchesSchema('RatingSummary', $summary);
    }

    public function testTheListOfThePanelFiltersByStatusNewestFirstAndPagesWithACursor(): void
    {
        $productId = $this->deliveredProduct();
        $this->putJson($this->own($productId), ['rating' => 3], TestTokenFactory::customer());
        $first = $this->pendingReviewIdOf($productId);
        for ($i = 0; $i < 21; ++$i) {
            $this->connection->executeStatement(
                "INSERT INTO review_product_review (id, product_id, customer_id, author_name, rating, body, status, submitted_at, version) VALUES (?, ?, ?, 'Anna N.', 5, NULL, 'pending', now() - make_interval(mins => ?), 1)",
                [Uuid::v7()->toRfc4122(), $productId, 'customer-'.$i, $i + 1],
            );
        }

        $page = $this->getJson('/api/v1/admin/reviews?status=pending&perPage=20', self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertIsArray($page['items']);
        self::assertCount(20, $page['items']);
        self::assertIsArray($page['items'][0]);
        self::assertSame($first, $page['items'][0]['id'], 'the latest written first');
        self::assertSame(['value' => 22, 'capped' => false], $page['total']);
        self::assertIsString($page['nextCursor']);
        $next = $this->getJson('/api/v1/admin/reviews?status=pending&perPage=20&after='.rawurlencode($page['nextCursor']), self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertIsArray($next['items']);
        self::assertCount(2, $next['items']);
        self::assertNull($next['nextCursor']);
        self::assertNull($next['total']);
        self::assertSame([], $this->getJson('/api/v1/admin/reviews?status=approved', self::staff([DefaultStaffRoles::ADMINISTRATOR]))['items']);
        $all = $this->getJson('/api/v1/admin/reviews', self::staff([DefaultStaffRoles::ADMINISTRATOR]))['items'];
        self::assertIsArray($all);
        self::assertCount(22, $all, 'all statuses without one, 25 on a page by default');
        $ofProduct = $this->getJson('/api/v1/admin/reviews?perPage=5&productId='.strtoupper($productId), self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertIsArray($ofProduct['items']);
        self::assertCount(5, $ofProduct['items']);
        self::assertSame(['value' => 22, 'capped' => false], $ofProduct['total']);
        self::assertSame([], $this->getJson('/api/v1/admin/reviews?productId='.Uuid::v7()->toRfc4122(), self::staff([DefaultStaffRoles::ADMINISTRATOR]))['items']);

        self::assertSame(['status'], $this->violationPaths(400, $this->getJson('/api/v1/admin/reviews?status=Pending', self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
        self::assertSame(['after'], $this->violationPaths(400, $this->getJson('/api/v1/admin/reviews?after=abc', self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
    }

    public function testTheStorePagesThePublishedReviewsAndCachesThem(): void
    {
        $productId = $this->deliveredProduct();
        for ($i = 0; $i < 11; ++$i) {
            $this->connection->executeStatement(
                "INSERT INTO review_product_review (id, product_id, customer_id, author_name, rating, body, status, submitted_at, moderated_at, moderated_by, version) VALUES (?, ?, ?, 'Anna N.', 5, 'Dobre.', 'approved', now(), now() - make_interval(mins => ?), 'kc-staff-1', 2)",
                [Uuid::v7()->toRfc4122(), $productId, 'customer-'.$i, $i],
            );
        }
        $this->connection->executeStatement('INSERT INTO review_product_rating (product_id, stars_5) VALUES (?, 11)', [$productId]);

        $first = $this->published($productId);

        self::assertSame('max-age=60, public, s-maxage=3600', $this->response()->headers->get('Cache-Control'));
        self::assertSame('catalog product-'.$productId, $this->response()->headers->get('xkey'));
        self::assertCount(10, $first['items']);
        self::assertSame(2, $first['nextPage']);
        self::assertSame(['average' => 5, 'count' => 11], array_intersect_key($first['summary'], ['average' => 0, 'count' => 0]));
        $second = $this->published($productId, 2);
        self::assertCount(1, $second['items']);
        self::assertNull($second['nextPage']);
        self::assertSame(['page'], $this->violationPaths(400, $this->getJson('/api/v1/products/'.$productId.'/reviews?page=101', null)));
        self::assertSame(['page'], $this->violationPaths(400, $this->getJson('/api/v1/products/'.$productId.'/reviews?page=x', null)));
        $this->client->request('HEAD', '/api/v1/products/'.$productId.'/reviews');
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, list<string>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'no rating' => [['body' => 'Dobre.'], ['rating']];
        yield 'rating 0' => [['rating' => 0], ['rating']];
        yield 'rating 6' => [['rating' => 6], ['rating']];
        yield 'rating as text' => [['rating' => '5'], ['rating']];
        yield 'rating as float' => [['rating' => 4.5], ['rating']];
        yield 'body no text' => [['rating' => 5, 'body' => ['a']], ['body']];
        yield 'body too long' => [['rating' => 5, 'body' => str_repeat('ą', 2001)], ['body']];
        yield 'body with a tab' => [['rating' => 5, 'body' => "Dobre\tbuty"], ['body']];
        yield 'body with a line separator' => [['rating' => 5, 'body' => "Dobre\u{2028}buty"], ['body']];
        yield 'empty body' => ['', ['rating']];
    }

    /**
     * @param array<string, mixed>|string $body
     * @param list<string>                $paths
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidReviewIsRefusedAtItsField(array|string $body, array $paths): void
    {
        $productId = $this->deliveredProduct();

        self::assertSame($paths, $this->violationPaths(422, $this->putJson($this->own($productId), $body, TestTokenFactory::customer())));
        self::assertSame(0, $this->reviews());
    }

    public function testABodyOfWhiteSpaceOnlyIsARatingWithoutText(): void
    {
        $productId = $this->deliveredProduct();

        $written = $this->putJson($this->own($productId), ['rating' => 5, 'body' => " \u{00A0}\n "], TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(201);
        self::assertNull($written['body']);
    }

    public function testTheWritesOfACustomerAreLimited(): void
    {
        $productId = $this->deliveredProduct();
        for ($i = 0; $i < self::LIMIT; ++$i) {
            $this->putJson($this->own($productId), ['rating' => 5], TestTokenFactory::customer());
            self::assertContains($this->response()->getStatusCode(), [200, 201]);
        }

        $problem = $this->putJson($this->own($productId), ['rating' => 4], TestTokenFactory::customer());

        $this->assertProblem(429, $problem);
        self::assertGreaterThan(0, (int) $this->response()->headers->get('Retry-After'));
        self::assertSame(5, $this->connection->fetchOne('SELECT rating FROM review_product_review'));
        // The limit is of the account: another customer still writes.
        $this->putJson($this->own($productId), ['rating' => 4], TestTokenFactory::customer(['sub' => self::OTHER_CUSTOMER]));
        self::assertResponseStatusCodeSame(409);
    }

    /**
     * A product the customer of TestTokenFactory has received: an order of theirs with it, paid and delivered.
     */
    private function deliveredProduct(): string
    {
        [$variant, $productId] = OrderingFixture::variant($this->connection, 10_000, 5);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$variant, 2]]);
        $placed = $this->dispatch(new PlaceOrder(CartReference::customer(TestTokenFactory::CUSTOMER_ID), 'jan.kowalski@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', OrderingFixture::freeDeliveryMethod($this->connection), 2 * 12_300, OrderingFixture::expectedOfCustomerCart($this->connection, TestTokenFactory::CUSTOMER_ID), 'key-'.Uuid::v7()->toRfc4122()));
        self::assertInstanceOf(PlacedOrder::class, $placed);
        $orderId = $placed->order->orderId;
        $this->dispatch(new MarkOrderPaid($orderId, Uuid::v7()->toRfc4122(), 2 * 12_300, 'PLN', new \DateTimeImmutable()));
        $this->entityManager->clear();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'anna', null, PickingPlans::of(self::getContainer(), $orderId)));
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Deliver, 3, null, 'kc-staff-1', 'anna'));
        $this->entityManager->clear();

        return $productId;
    }

    private function own(string $productId): string
    {
        return '/api/v1/me/reviews/'.$productId;
    }

    private function decision(string $reviewId, string $decision): string
    {
        return '/api/v1/admin/reviews/'.$reviewId.'/'.$decision;
    }

    /**
     * @return array<mixed>
     */
    private function pendingReviewOf(string $productId): array
    {
        $items = $this->getJson('/api/v1/admin/reviews?status=pending', self::staff([DefaultStaffRoles::ADMINISTRATOR]))['items'];
        self::assertIsArray($items);
        foreach ($items as $item) {
            self::assertIsArray($item);
            if ($productId === $item['productId']) {
                return $item;
            }
        }
        self::fail('No pending review of the product.');
    }

    private function pendingReviewIdOf(string $productId): string
    {
        $id = $this->pendingReviewOf($productId)['id'];
        self::assertIsString($id);

        return $id;
    }

    private function ownStatus(string $productId): mixed
    {
        $own = $this->getJson($this->own($productId), TestTokenFactory::customer());
        self::assertIsArray($own['review']);

        return $own['review']['status'];
    }

    /**
     * @return array{summary: array{average: int|float|null, count: int, stars: list<array<string, mixed>>}, items: list<array<string, mixed>>, nextPage: ?int}
     */
    private function published(string $productId, int $page = 1): array
    {
        $reviews = $this->getJson('/api/v1/products/'.$productId.'/reviews'.(1 === $page ? '' : '?page='.$page), null);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['summary', 'items', 'nextPage'], array_keys($reviews));
        self::assertIsArray($reviews['summary']);
        self::assertIsArray($reviews['items']);

        /** @var array{summary: array{average: int|float|null, count: int, stars: list<array<string, mixed>>}, items: list<array<string, mixed>>, nextPage: ?int} $reviews */
        return $reviews;
    }

    /**
     * @return list<int> the counts of 1 to 5 stars stored for the product, zeros without a row
     */
    private function stars(string $productId): array
    {
        $row = $this->connection->fetchAssociative('SELECT stars_1, stars_2, stars_3, stars_4, stars_5 FROM review_product_rating WHERE product_id = ?', [$productId]);

        return false === $row ? [0, 0, 0, 0, 0] : array_map(static function (mixed $count): int {
            \assert(\is_int($count));

            return $count;
        }, array_values($row));
    }

    private function reviews(): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM review_product_review');
        \assert(\is_int($count));

        return $count;
    }

    /**
     * @param array<mixed> $problem
     */
    private function assertShopConflict(string $type, string $detail, array $problem): void
    {
        $this->assertProblem(409, $problem);
        self::assertSame(['type' => $type, 'title' => 'Conflict', 'status' => 409, 'detail' => $detail], $problem);
    }

    /**
     * A 409 of the panel: its `type` is in the enum of ReviewModerationConflictProblem.
     *
     * @param array<mixed> $problem
     */
    private function assertReviewConflict(string $type, string $detail, array $problem): void
    {
        $this->assertProblem(409, $problem);
        self::assertSame(['type' => $type, 'title' => 'Conflict', 'status' => 409, 'detail' => $detail], $problem);
        $properties = self::schema('ReviewModerationConflictProblem')['properties'] ?? null;
        self::assertIsArray($properties);
        self::assertIsArray($properties['type'] ?? null);
        self::assertIsArray($properties['type']['enum'] ?? null);
        self::assertContains($type, $properties['type']['enum']);
    }
}
