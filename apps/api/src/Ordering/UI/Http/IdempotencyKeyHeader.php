<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\InvalidOrderInput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The Idempotency-Key header of the placement of an order and of a return request: a missing or malformed key is a 400
 * with a violation of the header, like a bad query parameter.
 */
final class IdempotencyKeyHeader
{
    public const string NAME = 'Idempotency-Key';

    /**
     * @throws BadRequestHttpException
     */
    public static function of(Request $request): string
    {
        $key = $request->headers->get(self::NAME);
        if (null === $key) {
            throw self::badKey($key, 'Nagłówek Idempotency-Key jest wymagany.');
        }
        try {
            return IdempotencyKey::fromString($key)->toString();
        } catch (InvalidOrderInput $invalid) {
            throw self::badKey($key, $invalid->getMessage());
        }
    }

    private static function badKey(?string $key, string $message): BadRequestHttpException
    {
        $violations = new ConstraintViolationList([new ConstraintViolation($message, $message, [], $key, self::NAME, $key)]);

        return new BadRequestHttpException($message, new ValidationFailedException($key, $violations));
    }
}
