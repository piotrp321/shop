<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * The paging cursor of the list of reviews is not one that was handed out. The message never contains the submitted
 * value.
 */
final class InvalidReviewCursor extends \DomainException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct('Nieprawidłowy kursor stronicowania.');
    }
}
