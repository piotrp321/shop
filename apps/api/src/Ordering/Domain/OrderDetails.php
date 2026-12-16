<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The details of an order staff may correct before the shipment (docs/features/order-edit/spec.md, E1): the contact,
 * the shipping address or the pickup point, and the billing details. fields() flattens them into the fields of the
 * history; the pickup point is one field, its name, code and address.
 */
final readonly class OrderDetails
{
    /** The fields of the history, in the order of the panel. */
    public const array FIELDS = [
        'email', 'fullName', 'phone', 'street', 'postalCode', 'city', 'pickupPoint',
        'billingType', 'billingName', 'billingNip', 'billingStreet', 'billingPostalCode', 'billingCity',
    ];

    public function __construct(
        public Contact $contact,
        public ?ShippingAddress $shippingAddress,
        public ?OrderPickupPoint $pickupPoint,
        public ?BillingDetails $billingDetails,
    ) {
    }

    /**
     * @return array<string, ?string> every field of FIELDS
     */
    public function fields(): array
    {
        $point = $this->pickupPoint;
        $billing = $this->billingDetails;

        return [
            'email' => $this->contact->email()->toString(),
            'fullName' => $this->contact->fullName(),
            'phone' => $this->contact->phone(),
            'street' => $this->shippingAddress?->street(),
            'postalCode' => $this->shippingAddress?->postalCode(),
            'city' => $this->shippingAddress?->city(),
            'pickupPoint' => null === $point ? null : \sprintf('%s (%s), %s, %s %s', $point->name(), $point->code(), $point->street(), $point->postalCode(), $point->city()),
            'billingType' => $billing?->type(),
            'billingName' => $billing?->name(),
            'billingNip' => $billing?->nip(),
            'billingStreet' => $billing?->street(),
            'billingPostalCode' => $billing?->postalCode(),
            'billingCity' => $billing?->city(),
        ];
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string}> the fields that differ, [before, after], in the order of FIELDS
     */
    public function changesTo(self $after): array
    {
        $before = $this->fields();
        $changes = [];
        foreach ($after->fields() as $field => $value) {
            if ($before[$field] !== $value) {
                $changes[$field] = [$before[$field], $value];
            }
        }

        return $changes;
    }
}
