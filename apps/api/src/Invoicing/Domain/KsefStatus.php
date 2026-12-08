<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * Where a document is in KSeF (docs/features/invoicing/spec.md, "KSeF"): not sent (`off`, KSeF off at the issue or a
 * document of the generator), waiting to be sent, a correction waiting for the KSeF number of its invoice, being
 * processed, accepted or rejected.
 */
enum KsefStatus: string
{
    case Off = 'off';
    case Queued = 'queued';
    case Waiting = 'waiting';
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
