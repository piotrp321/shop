<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\View\ReturnRequestView;

/**
 * The request a submission ended with; replayed when it is the request of an earlier submission with the same key and
 * the same content.
 */
final readonly class SubmittedReturnRequest
{
    public function __construct(
        public ReturnRequestView $request,
        public bool $replayed,
    ) {
    }
}
