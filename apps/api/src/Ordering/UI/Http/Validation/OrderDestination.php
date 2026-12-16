<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Validation;

use App\Ordering\UI\Http\PlaceCustomerOrderRequest;
use App\Ordering\UI\Http\PlaceGuestOrderRequest;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Where an order goes (docs/features/checkout-delivery/spec.md, D8): the whole shipping address without a pickup point,
 * no address with one, and the billing details with one (D12). The fields check their own format; this only checks
 * which of them are present, at the field itself, so the violations keep the order of the fields. The kind of the
 * chosen method is checked by the handler, which knows the method.
 */
final class OrderDestination
{
    private const array REQUIRED = ['street' => 'Ulica i numer są wymagane.', 'postalCode' => 'Kod pocztowy jest wymagany.', 'city' => 'Miejscowość jest wymagana.'];

    /**
     * A field of the shipping address: required without a point, none with one.
     */
    public static function address(mixed $value, ExecutionContextInterface $context): void
    {
        $field = (string) preg_replace('/^.*\./', '', $context->getPropertyPath());
        if (null === self::request($context)->pickupPointId) {
            if (null === $value) {
                $context->addViolation(self::REQUIRED[$field]);
            }

            return;
        }
        if (null !== $value) {
            $context->addViolation('Przy odbiorze w punkcie nie podawaj adresu dostawy.');
        }
    }

    public static function billingDetails(mixed $value, ExecutionContextInterface $context): void
    {
        if (null === $value && null !== self::request($context)->pickupPointId) {
            $context->addViolation('Przy odbiorze w punkcie podaj dane do faktury.');
        }
    }

    private static function request(ExecutionContextInterface $context): PlaceCustomerOrderRequest|PlaceGuestOrderRequest
    {
        $request = $context->getObject();
        \assert($request instanceof PlaceCustomerOrderRequest || $request instanceof PlaceGuestOrderRequest);

        return $request;
    }
}
