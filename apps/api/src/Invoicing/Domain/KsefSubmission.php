<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * What KSeF answered about a sent document (docs/features/invoicing/spec.md, "Dane"): the reference of the sending,
 * then either the KSeF number and the moment of the acceptance or the rejection. It holds no data of the buyer (D10).
 */
final readonly class KsefSubmission
{
    private function __construct(
        public string $reference,
        public ?KsefNumber $number,
        public ?\DateTimeImmutable $acceptedAt,
        public ?KsefRejection $rejection,
    ) {
    }

    public static function sent(string $reference): self
    {
        return new self($reference, null, null, null);
    }

    public function accepted(KsefNumber $number, \DateTimeImmutable $acceptedAt): self
    {
        return new self($this->reference, $number, $acceptedAt, null);
    }

    public function rejected(KsefRejection $rejection): self
    {
        return new self($this->reference, null, null, $rejection);
    }

    /**
     * A submission as stored.
     */
    public static function stored(string $reference, ?KsefNumber $number, ?\DateTimeImmutable $acceptedAt, ?KsefRejection $rejection): self
    {
        return new self($reference, $number, $acceptedAt, $rejection);
    }
}
