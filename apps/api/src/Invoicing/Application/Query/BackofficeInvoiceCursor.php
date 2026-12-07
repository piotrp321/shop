<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

use App\Shared\Domain\CursorText;

/**
 * The position after a document in a sort of the invoice list of the panel: (issued_at, id) or (total_gross, id), in
 * either direction. Handed out as opaque text (CursorText) of a JSON object `{"s": the key of the sort, "v": moment in
 * microseconds or amount, "i": id}`; a cursor of one sort is no cursor of another.
 */
final readonly class BackofficeInvoiceCursor
{
    /**
     * @param \DateTimeImmutable|int $value the moment of the issue or the gross in grosze (negative for a correction)
     */
    private function __construct(
        public BackofficeInvoiceSort $sort,
        public \DateTimeImmutable|int $value,
        public string $id,
    ) {
    }

    public static function after(BackofficeInvoiceListItem $item, BackofficeInvoiceSort $sort): self
    {
        return new self($sort, $sort->byTotal() ? $item->totalGross : $item->issuedAt, $item->invoiceId);
    }

    /**
     * @throws InvalidBackofficeInvoiceCursor also for a cursor of another sort
     */
    public static function decode(string $text, BackofficeInvoiceSort $sort): self
    {
        $data = CursorText::decode($text, ['s', 'v', 'i']) ?? throw new InvalidBackofficeInvoiceCursor();
        if ($sort->value !== $data['s'] || !CursorText::isUuid($data['i'])) {
            throw new InvalidBackofficeInvoiceCursor();
        }
        $value = $sort->byTotal()
            // An amount of grosze is a whole number of a JSON number (a text or a fraction is no amount).
            ? (\is_int($data['v']) ? $data['v'] : null)
            : CursorText::decodeMoment($data['v'], CursorText::MICROSECONDS);

        return new self($sort, $value ?? throw new InvalidBackofficeInvoiceCursor(), $data['i']);
    }

    public function encode(): string
    {
        return CursorText::encode([
            's' => $this->sort->value,
            'v' => $this->value instanceof \DateTimeImmutable ? CursorText::moment($this->value, CursorText::MICROSECONDS) : $this->value,
            'i' => $this->id,
        ]);
    }
}
