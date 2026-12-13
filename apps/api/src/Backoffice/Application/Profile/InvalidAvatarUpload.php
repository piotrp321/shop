<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Profile;

use App\Shared\Domain\Exception\InvalidInput;

/** The request carries no usable file: a 422 with a Polish detail for the staff member. */
final class InvalidAvatarUpload extends \DomainException implements InvalidInput
{
    public static function missingFile(): self
    {
        return new self('Wybierz plik ze zdjęciem.');
    }

    public static function tooLarge(int $maxBytes): self
    {
        return new self(\sprintf('Plik jest za duży (najwyżej %d MB).', intdiv($maxBytes, 1024 * 1024)));
    }

    public static function notReceived(): self
    {
        return new self('Nie udało się odebrać pliku. Spróbuj ponownie.');
    }
}
