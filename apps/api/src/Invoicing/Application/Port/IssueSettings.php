<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\Seller;

/**
 * What the settings of the shop give a document at its issue: the seller and whether KSeF is on.
 */
final readonly class IssueSettings
{
    public function __construct(public Seller $seller, public bool $ksefEnabled)
    {
    }
}
