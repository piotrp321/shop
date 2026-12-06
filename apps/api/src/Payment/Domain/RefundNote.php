<?php

declare(strict_types=1);

namespace App\Payment\Domain;

use App\Shared\Domain\Text;

/**
 * The rules of the note of a staff member to a refund of a payment: one line, a text by the rule of texts (Text: no
 * forbidden character, so no line break or tab either, looked for in the note as it came; the ends trimmed of white
 * space and invisible characters), at most 500 characters once trimmed. A note without a visible character is no
 * note.
 */
final class RefundNote
{
    public const int MAX_LENGTH = 500;

    /**
     * @throws InvalidPaymentInput
     */
    public static function optional(?string $note): ?string
    {
        if (null === $note) {
            return null;
        }
        if (Text::hasForbiddenCharacters($note)) {
            throw InvalidPaymentInput::noteCharacters();
        }
        $trimmed = Text::normalize($note);
        if ('' === $trimmed) {
            return null;
        }
        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidPaymentInput::noteTooLong();
        }

        return $trimmed;
    }
}
