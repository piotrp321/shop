<?php

declare(strict_types=1);

namespace App\Configuration\Domain;

/**
 * The settings of the KSeF fake (docs/features/invoicing/spec.md, D9): whether new documents are sent to it, and
 * whether it refuses them, to show the path of a refusal in the demo.
 */
final readonly class KsefSettings
{
    public function __construct(
        public bool $enabled,
        public bool $simulateRejections,
    ) {
    }
}
