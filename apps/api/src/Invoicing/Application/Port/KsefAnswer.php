<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefRejection;

/**
 * The state of a sending in KSeF: still processed, accepted with the KSeF number, or rejected.
 */
final readonly class KsefAnswer
{
    private function __construct(
        public ?KsefNumber $number,
        public ?\DateTimeImmutable $acceptedAt,
        public ?KsefRejection $rejection,
    ) {
    }

    public static function processing(): self
    {
        return new self(null, null, null);
    }

    public static function accepted(KsefNumber $number, \DateTimeImmutable $acceptedAt): self
    {
        return new self($number, $acceptedAt, null);
    }

    public static function rejected(KsefRejection $rejection): self
    {
        return new self(null, null, $rejection);
    }

    public function isProcessing(): bool
    {
        return null === $this->number && null === $this->rejection;
    }
}
