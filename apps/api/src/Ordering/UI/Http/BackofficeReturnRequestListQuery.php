<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\ListBackofficeReturnRequests;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/admin/return-requests. The violation messages never contain the submitted value.
 */
final readonly class BackofficeReturnRequestListQuery
{
    /** The values of ReturnRequestStatus. */
    public const array STATUSES = ['submitted', 'accepted', 'rejected'];
    /** The values of ReturnRequestKind. */
    public const array KINDS = ['withdrawal', 'complaint'];

    public function __construct(
        #[Assert\Choice(choices: self::STATUSES, message: 'Status zgłoszenia jest nieprawidłowy.')]
        public ?string $status = null,
        #[Assert\Choice(choices: self::KINDS, message: 'Rodzaj zgłoszenia jest nieprawidłowy.')]
        public ?string $kind = null,
        #[Assert\Length(min: 1, max: BackofficeOrderListQuery::MAX_CURSOR_LENGTH)]
        public ?string $after = null,
        #[Assert\Range(min: 1, max: ListBackofficeReturnRequests::MAX_PER_PAGE)]
        public int $perPage = ListBackofficeReturnRequests::DEFAULT_PER_PAGE,
    ) {
    }
}
