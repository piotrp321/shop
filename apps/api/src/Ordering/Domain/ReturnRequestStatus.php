<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * A request waits for the decision of staff (`submitted`), then is accepted (a return of the order) or rejected with
 * a reason; the decision is final.
 */
enum ReturnRequestStatus: string
{
    case Submitted = 'submitted';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
