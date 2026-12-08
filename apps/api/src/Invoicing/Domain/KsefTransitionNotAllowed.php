<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Exception\Conflict;

/**
 * A move of the state of a document in KSeF that its present state does not allow (docs/features/invoicing/spec.md,
 * "KSeF"), e.g. a retry of a document that is not rejected.
 */
final class KsefTransitionNotAllowed extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Stan dokumentu w KSeF nie pozwala na tę operację.');
    }
}
