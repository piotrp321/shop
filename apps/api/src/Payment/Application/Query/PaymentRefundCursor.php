<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

use App\Shared\Domain\CursorText;

/**
 * The position after a refund in its list: (refund_required_at, id) of a pending one, (refund_completed_at, id) of a
 * completed one; both moments are stored in whole seconds. Handed out as opaque text (CursorText) of a JSON object
 * `{"s": the state, "t": the moment, "i": the payment id}`; a cursor of one state is no cursor of the other.
 */
final readonly class PaymentRefundCursor
{
    public function __construct(
        public PaymentRefundState $state,
        public \DateTimeImmutable $at,
        public string $paymentId,
    ) {
    }

    /**
     * @throws InvalidPaymentRefundCursor also for a cursor of the other state
     */
    public static function decode(string $text, PaymentRefundState $state): self
    {
        $data = CursorText::decode($text, ['s', 't', 'i']) ?? throw new InvalidPaymentRefundCursor();
        if ($state->value !== $data['s'] || !CursorText::isUuid($data['i'])) {
            throw new InvalidPaymentRefundCursor();
        }
        $at = CursorText::decodeMoment($data['t'], CursorText::SECONDS) ?? throw new InvalidPaymentRefundCursor();

        return new self($state, $at, $data['i']);
    }

    public function encode(): string
    {
        return CursorText::encode(['s' => $this->state->value, 't' => CursorText::moment($this->at, CursorText::SECONDS), 'i' => $this->paymentId]);
    }
}
