<?php

declare(strict_types=1);

namespace App\Review\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A rating or a text that breaks the rules of a review. The API checks the same rules first, with the same messages;
 * the message never contains the submitted value.
 */
final class InvalidReviewInput extends \DomainException implements InvalidInput
{
    public static function rating(): self
    {
        return new self('Ocena musi być liczbą od 1 do 5.');
    }

    public static function bodyCharacters(): self
    {
        return new self('Treść opinii zawiera niedozwolone znaki.');
    }

    public static function bodyTooLong(): self
    {
        return new self(\sprintf('Treść opinii może mieć najwyżej %d znaków.', ProductReview::BODY_MAX_LENGTH));
    }
}
