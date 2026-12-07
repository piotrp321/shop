<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderLine;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The `lines` of the panel's bodies about the pieces of a returned order (the return, its quote and the restock): a
 * list of at most 50 objects with a variant (a UUID) and a quantity (0 to 99). The shape gives at most one violation,
 * at the first wrong place: the list, an element or its field. Which variants belong to the order and how many pieces
 * it has is the order's rule.
 */
final class ReturnLinesInput
{
    private const string LINES = 'Lista pozycji musi być listą najwyżej 50 pozycji.';
    private const string LINE = 'Pozycja musi być obiektem z wariantem i liczbą sztuk.';
    private const string VARIANT_ID = 'Identyfikator wariantu musi być UUID.';
    private const string QUANTITY = 'Liczba sztuk musi być liczbą całkowitą od 0 do 99.';

    /**
     * @return array{string, string}|null the path (`lines`, `lines[i]` or `lines[i].field`) and the message, null for a list of the shape
     */
    public static function violation(mixed $lines): ?array
    {
        if (!\is_array($lines) || !array_is_list($lines) || \count($lines) > Order::MAX_LINES) {
            return ['lines', self::LINES];
        }
        foreach ($lines as $index => $line) {
            $violation = self::violationOf($line);
            if (null !== $violation) {
                return ['lines['.$index.']'.$violation[0], $violation[1]];
            }
        }

        return null;
    }

    /**
     * @return list<ReturnLine> the lines of a list validated by violation()
     */
    public static function lines(mixed $lines): array
    {
        \assert(\is_array($lines) && array_is_list($lines));

        return array_map(static function (mixed $line): ReturnLine {
            \assert(\is_array($line) && \is_string($line['variantId'] ?? null) && \is_int($line['quantity'] ?? null));

            return new ReturnLine($line['variantId'], $line['quantity']);
        }, $lines);
    }

    /**
     * The order refused the returned quantities: a 422 with the violation at the element and field it names, or at
     * the list, like a violation of the body.
     */
    public static function unprocessable(object $body, InvalidReturnQuantities $refused): UnprocessableEntityHttpException
    {
        $path = null === $refused->index ? 'lines' : 'lines['.$refused->index.'].'.$refused->field;

        return new UnprocessableEntityHttpException(previous: new ValidationFailedException($body, new ConstraintViolationList([
            new ConstraintViolation($refused->getMessage(), null, [], $body, $path, null),
        ])));
    }

    /**
     * @return array{string, string}|null the path inside the element (`''` for the element) and the message, null for none
     */
    private static function violationOf(mixed $line): ?array
    {
        if (!\is_array($line) || ([] !== $line && array_is_list($line))) {
            return ['', self::LINE];
        }
        $variantId = $line['variantId'] ?? null;
        if (!\is_string($variantId) || 1 !== preg_match('/^'.BackofficeOrderController::UUID.'$/D', $variantId)) {
            return ['.variantId', self::VARIANT_ID];
        }
        $quantity = $line['quantity'] ?? null;
        if (!\is_int($quantity) || $quantity < 0 || $quantity > OrderLine::MAX_QUANTITY) {
            return ['.quantity', self::QUANTITY];
        }

        return null;
    }
}
