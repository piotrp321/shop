<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Stock\StockNote;
use App\Shared\Domain\Text;

/**
 * The note of a correction and of a receipt as a field of a request: the one message of its characters (TextCharacters
 * with StockNote::ALLOWED) and whether it is no note.
 */
final class StockNoteRules
{
    public const string BAD_CHARACTERS = 'Notatka nie może zawierać znaków sterujących (poza tabulatorem i końcem wiersza).';

    private function __construct()
    {
    }

    /**
     * Whether the value is a text without a visible character, i.e. no note. A text with a forbidden character is not:
     * it has its own violation.
     */
    public static function isBlank(mixed $note): bool
    {
        return \is_string($note) && !Text::hasForbiddenCharacters($note, StockNote::ALLOWED) && '' === Text::normalize($note);
    }
}
