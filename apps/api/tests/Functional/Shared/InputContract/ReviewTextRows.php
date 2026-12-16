<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Review\Domain\ProductReview;

/**
 * Rows of the contract of texts of the operations of Review (TextRow): the text of the review of a customer, several
 * lines allowed and optional (a rating without text).
 */
final class ReviewTextRows
{
    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        yield TextRow::optional('PUT /api/v1/me/reviews/{productId}', InputCase::CUSTOMER, 'deliveredCustomerOrder', 'body', 'Wygodne buty', ['rating' => 5, 'body' => null],
            noValue: null, forbidden: 'Treść opinii zawiera niedozwolone znaki.', wrongType: 'Treść opinii musi być tekstem.',
            stored: TextRow::column('SELECT body FROM review_product_review WHERE product_id = :id', ['id' => '{productId}']),
            allowed: ProductReview::BODY_ALLOWED);
    }
}
