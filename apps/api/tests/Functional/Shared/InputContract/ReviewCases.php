<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Review\Application\Port\ListedReview;
use App\Review\Application\Query\BackofficeReviewCursor;
use Symfony\Component\Uid\Uuid;

/**
 * The query parameters of the reviews (docs/features/reviews/spec.md): the page of the published reviews of the store
 * and the status and cursor of the list of the panel.
 */
final class ReviewCases
{
    private const string PRODUCT_REVIEWS = 'GET /api/v1/products/{productId}/reviews';
    private const string REVIEWS = 'GET /api/v1/admin/reviews';

    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        $page = 'Numer strony musi być liczbą od 1 do 100.';
        foreach (['page=abc', 'page[]=x', 'page=0', 'page=101'] as $invalid) {
            yield InputCase::query(self::PRODUCT_REVIEWS, null, 'product', 'page', $invalid, 'page=100', $invalid, [['page', str_contains($invalid, '[]') || str_contains($invalid, 'abc') ? ValidatorRows::TYPE : $page]]);
        }

        $staff = InputCase::STAFF;
        $none = InputContractFixtures::NONE;
        $cursor = BackofficeReviewCursor::after(new ListedReview(Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122(), 'Jan K.', 5, null, 'pending', new \DateTimeImmutable(), 1))->encode();
        $badCursor = 'Kursor stronicowania jest nieprawidłowy.';
        foreach (['after[]=x' => ValidatorRows::TYPE, 'after=' => $badCursor, 'after=abc' => $badCursor, 'after='.str_repeat('a', 2049) => $badCursor, 'after=%FF' => ValidatorRows::CHARSET] as $invalid => $title) {
            yield InputCase::query(self::REVIEWS, $staff, $none, 'after', substr($invalid, 0, 20), 'after='.$cursor, $invalid, [['after', $title]]);
        }
        yield from ValidatorRows::perPage(self::REVIEWS, $staff, $none, 100);
        yield InputCase::query(self::REVIEWS, $staff, $none, 'status', 'status[]=x', 'status=pending', 'status[]=x', [['status', ValidatorRows::TYPE]]);
        yield InputCase::query(self::REVIEWS, $staff, $none, 'status', 'status=unknown', 'status=approved', 'status=unknown', [['status', 'Status opinii jest nieprawidłowy.']]);
        yield InputCase::query(self::REVIEWS, $staff, $none, 'productId', 'productId=abc', 'productId=0195f3a0-0000-7000-8000-000000000001', 'productId=abc', [['productId', 'Identyfikator produktu jest nieprawidłowy.']]);
        yield InputCase::query(self::REVIEWS, $staff, $none, 'productId', 'productId[]=x', 'productId=0195f3a0-0000-7000-8000-000000000001', 'productId[]=x', [['productId', ValidatorRows::TYPE]]);
    }
}
