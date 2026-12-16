<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The Idempotency-Key header of the creations through the panel (docs/features/admin-idempotency/spec.md): 1 to 100
 * characters [A-Za-z0-9._:-], the format of the keys of the orders. A missing or malformed key is a 400 with a violation
 * of the header, like a bad query parameter.
 */
final class IdempotencyKeyHeader
{
    public const string NAME = 'Idempotency-Key';
    public const string PATTERN = '^[A-Za-z0-9._:-]{1,100}$';
    public const string DESCRIPTION = 'Key of the request, chosen by the client (e.g. a UUID made when the form opens) and sent again on a retry: '
        .'1 to 100 characters, letters, digits, ".", "_", ":" or "-". The key belongs to the staff member of the token.';
    public const string REPLAY = ' Sending the request again with the same `Idempotency-Key` and body creates nothing and answers 200 with the '
        .'object the key created; the same key with another body or for another operation is a 409 (`creation-key-reused`) '
        .'that tells nothing of that object. A refused request (4xx) leaves the key free.';

    /**
     * @throws BadRequestHttpException
     */
    public static function of(Request $request): string
    {
        $key = $request->headers->get(self::NAME);
        if (null === $key) {
            throw self::badKey($key, 'Nagłówek Idempotency-Key jest wymagany.');
        }
        if (1 !== preg_match('/'.self::PATTERN.'/D', $key)) {
            throw self::badKey($key, 'Nieprawidłowy klucz żądania.');
        }

        return $key;
    }

    private static function badKey(?string $key, string $message): BadRequestHttpException
    {
        $violations = new ConstraintViolationList([new ConstraintViolation($message, $message, [], $key, self::NAME, $key)]);

        return new BadRequestHttpException($message, new ValidationFailedException($key, $violations));
    }
}
