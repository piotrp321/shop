<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The Idempotency-Key header of the creation of a staff account: 1 to 100 characters [A-Za-z0-9._:-], the format of the
 * keys of the orders. A missing or malformed key is a 400 with a violation of the header, like a bad query parameter.
 */
final class StaffCreationKeyHeader
{
    public const string NAME = 'Idempotency-Key';
    public const string PATTERN = '^[A-Za-z0-9._:-]{1,100}$';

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
