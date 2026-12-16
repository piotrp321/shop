<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * Corrected details that do not fit the order (docs/features/order-edit/spec.md, E4): an address for an order to a
 * pickup point, a point for a courier order, a missing part of the address, missing billing details with a pickup
 * point or an unknown point. It names the field of the request, so the API puts the message at that field. The
 * message never contains the submitted value.
 */
final class InvalidOrderDetails extends \DomainException implements InvalidInput
{
    private function __construct(
        public readonly string $field,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function addressWithPickupPoint(string $field): self
    {
        return new self($field, 'Przy odbiorze w punkcie nie podawaj adresu dostawy.');
    }

    public static function addressMissing(string $field): self
    {
        return new self($field, match ($field) {
            'street' => 'Ulica i numer są wymagane.',
            'postalCode' => 'Kod pocztowy jest wymagany.',
            default => 'Miejscowość jest wymagana.',
        });
    }

    public static function pickupPointOfCourierOrder(): self
    {
        return new self('pickupPointId', 'To zamówienie nie ma odbioru w punkcie.');
    }

    public static function pickupPoint(): self
    {
        return new self('pickupPointId', 'Wybierz dostępny punkt odbioru.');
    }

    public static function guestEmailBeforePayment(): self
    {
        return new self('email', 'E-mail zamówienia gościa można poprawić dopiero po jego opłaceniu.');
    }

    public static function billingForPickupPoint(): self
    {
        return new self('billingDetails', 'Przy odbiorze w punkcie podaj dane do faktury.');
    }
}
