<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of PUT /api/v1/admin/orders/{orderId}/tracking-number. Both keys are required. The values are taken as JSON
 * gives them and validated, never cast; the number follows the rules of TrackingNumber, with its messages.
 */
final readonly class ChangeTrackingNumberRequest
{
    public function __construct(
        public mixed $trackingNumber,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
    ) {
    }

    /**
     * The number is a text of the shape of TrackingNumber, or none; at most one violation.
     */
    #[Assert\Callback]
    public function validateTrackingNumber(ExecutionContextInterface $context): void
    {
        $violation = TrackingNumberInput::violation($this->trackingNumber);
        if (null !== $violation) {
            $context->buildViolation($violation)->atPath('trackingNumber')->addViolation();
        }
    }
}
