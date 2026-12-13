<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\Query\ListBackofficeReviews;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/admin/reviews. The violation messages never contain the submitted value.
 */
final readonly class BackofficeReviewListQuery
{
    /** The values of ReviewStatus. */
    public const array STATUSES = ['pending', 'approved', 'rejected'];
    public const int MAX_CURSOR_LENGTH = 2048;
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';

    public function __construct(
        #[Assert\Choice(choices: self::STATUSES, message: 'Status opinii jest nieprawidłowy.')]
        public ?string $status = null,
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH, minMessage: self::BAD_CURSOR, maxMessage: self::BAD_CURSOR)]
        public ?string $after = null,
        #[Assert\Range(min: 1, max: ListBackofficeReviews::MAX_PER_PAGE)]
        public int $perPage = ListBackofficeReviews::DEFAULT_PER_PAGE,
        #[Assert\NotBlank(allowNull: true, message: 'Identyfikator produktu jest nieprawidłowy.')]
        #[Assert\Uuid(message: 'Identyfikator produktu jest nieprawidłowy.')]
        public ?string $productId = null,
    ) {
    }
}
