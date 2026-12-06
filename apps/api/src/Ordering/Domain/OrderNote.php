<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Text;

/**
 * An internal note of a staff member on an order (docs/features/admin-tools/spec.md, N1–N4): only written, never
 * changed or removed, and outside the aggregate Order, so writing one does not change the version of the order. The
 * text follows the rule of texts (Text) with its lines kept: a tab and the line breaks are allowed, the ends are
 * trimmed of white space and invisible characters, 1 to MAX_LENGTH characters once trimmed. An order takes at most
 * MAX_PER_ORDER notes.
 */
final readonly class OrderNote
{
    public const int MAX_LENGTH = 2000;
    public const int MAX_PER_ORDER = 500;
    /** The characters of the forbidden ones of Text that a note of several lines allows. */
    public const string ALLOWED = "\t\n\r";

    private function __construct(
        public string $id,
        public OrderId $orderId,
        public string $text,
        public string $staffId,
        public string $staffUsername,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @param string $id              a new UUID v7 the handler gives the note
     * @param int    $notesOfTheOrder the notes the order has, counted under the lock of its notes
     *
     * @throws InvalidOrderInput
     * @throws OrderNoteLimitReached
     */
    public static function write(string $id, OrderId $orderId, string $text, string $staffId, string $staffUsername, int $notesOfTheOrder, \DateTimeImmutable $now): self
    {
        if (Text::hasForbiddenCharacters($text, self::ALLOWED)) {
            throw InvalidOrderInput::noteCharacters();
        }
        $trimmed = Text::normalize($text);
        if ('' === $trimmed) {
            throw InvalidOrderInput::noteMissing();
        }
        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidOrderInput::orderNoteTooLong();
        }
        if ($notesOfTheOrder >= self::MAX_PER_ORDER) {
            throw new OrderNoteLimitReached();
        }

        return new self($id, $orderId, $trimmed, $staffId, $staffUsername, $now);
    }
}
