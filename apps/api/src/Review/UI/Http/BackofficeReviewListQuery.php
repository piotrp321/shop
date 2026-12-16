<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\Query\ListBackofficeReviews;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/admin/reviews. The violation messages never contain the submitted value.
 */
final class BackofficeReviewListQuery
{
    /** The values of ReviewStatus. */
    public const array STATUSES = ['pending', 'approved', 'rejected'];
    public const int MAX_CURSOR_LENGTH = 2048;
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';

    public function __construct(
        #[Assert\Choice(choices: self::STATUSES, message: 'Status opinii jest nieprawidłowy.')]
        public readonly ?string $status = null,
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH, minMessage: self::BAD_CURSOR, maxMessage: self::BAD_CURSOR)]
        public readonly ?string $after = null,
        #[Assert\NotBlank(allowNull: true, message: 'Identyfikator produktu jest nieprawidłowy.')]
        #[Assert\Uuid(message: 'Identyfikator produktu jest nieprawidłowy.')]
        public readonly ?string $productId = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: ListBackofficeReviews::MAX_PER_PAGE)]
    public int $perPage = ListBackofficeReviews::DEFAULT_PER_PAGE;
}
