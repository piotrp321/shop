<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

/**
 * A staff member accepts a request they saw at expectedVersion: a return of its order with the note (required, the
 * rule of a return from the panel) and the accepted pieces (null for every requested piece). The staff member is the
 * `sub` and the name of the token of the `backoffice` realm.
 */
final readonly class AcceptReturnRequest
{
    /**
     * @param list<ReturnLine>|null $lines
     */
    public function __construct(
        public string $requestId,
        public int $expectedVersion,
        public ?string $note,
        public ?array $lines,
        public string $staffId,
        public string $staffUsername,
    ) {
    }
}
