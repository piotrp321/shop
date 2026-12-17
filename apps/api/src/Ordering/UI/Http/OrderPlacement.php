<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Application\View\OrderView;
use App\Shared\Infrastructure\Http\ClientIp;
use App\Shared\Infrastructure\Http\RateLimit;
use App\Shared\Infrastructure\Http\RateLimitGate;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What both order endpoints do once they know the cart and the email: read the Idempotency-Key, dispatch PlaceOrder
 * (with the chosen delivery method)
 * with the address of the client (ClientIp, as the rate limits count it, for the limit of unpaid orders) and answer
 * with the order, 201 for a new one and 200 for the order of an earlier request with the same key and
 * content. A failure of the handler passes on wrapped (ProblemDetailsSubscriber unwraps it).
 *
 * An order with a discount code tells whether the code works (its 409 against a 201 or another 409), as the preview of
 * the code in the cart does, so it uses the limit of that preview too, by the address of the client on both routes
 * (spec: docs/features/abuse-limits/spec.md, L3): over it the answer is a 429 with a `type` of its own (the order would
 * pass without the code, which the 429 of the order placement does not say) and nothing is dispatched. Any text other
 * than the empty one counts, as in the preview. The limit counts before the key is looked up, as the limit of the
 * placement does: a retry of an order already placed counts too, and is answered with that order once it passes.
 */
final readonly class OrderPlacement
{
    public const string DISCOUNT_CODE_ATTEMPTS_TYPE = 'tag:piotrp321.github.io,2026:shop/problems/discount-code-attempts';
    public const string DISCOUNT_CODE_ATTEMPTS_DETAIL = 'Zbyt wiele prób użycia kodu rabatowego. Złóż zamówienie bez kodu albo spróbuj ponownie za kilka minut.';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private ClientIp $clientIp,
        private RateLimitGate $limits,
    ) {
    }

    /**
     * @param string $email trimmed and checked by the domain
     */
    public function place(Request $request, CartReference $cart, string $email, PlaceCustomerOrderRequest|PlaceGuestOrderRequest $details): JsonResponse
    {
        // Validated by the payload mapping: strings, an integer and an optional string.
        \assert(\is_string($details->fullName) && \is_string($details->phone) && \is_int($details->expectedTotalGross));
        // The address or a pickup point (OrderDestination).
        \assert((null === $details->street || \is_string($details->street)) && (null === $details->postalCode || \is_string($details->postalCode)) && (null === $details->city || \is_string($details->city)));
        \assert(\is_string($details->deliveryMethodId) && (null === $details->pickupPointId || \is_string($details->pickupPointId)));
        $saveAddress = $details instanceof PlaceCustomerOrderRequest && true === $details->saveAddress;
        \assert(null === $details->discountCode || \is_string($details->discountCode));
        $key = IdempotencyKeyHeader::of($request);
        if (null !== $details->discountCode && '' !== $details->discountCode) {
            $refusal = $this->limits->refusal($request, RateLimit::DISCOUNT_PREVIEW, RateLimit::BY_GUEST, ['type' => self::DISCOUNT_CODE_ATTEMPTS_TYPE, 'detail' => self::DISCOUNT_CODE_ATTEMPTS_DETAIL]);
            if (null !== $refusal) {
                return $refusal;
            }
        }

        $placed = $this->commandBus
            ->dispatch(new PlaceOrder($cart, $email, $details->fullName, $details->phone, $details->street, $details->postalCode, $details->city, $details->deliveryMethodId, $details->expectedTotalGross, self::expectedLines($details->expectedLines), $key, $details->discountCode, $this->clientIp->of($request), self::billingDetails($details->billingDetails), $details->pickupPointId, $saveAddress))
            ->last(HandledStamp::class)?->getResult();
        \assert($placed instanceof PlacedOrder);

        return new JsonResponse(self::body($placed->order), $placed->replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * The list as validated by the payload mapping (ExpectedLinesFormat): objects with a string `variantId` and an
     * integer `quantity`; other keys of an element are dropped.
     *
     * @return list<array{variantId: string, quantity: int}>
     */
    private static function expectedLines(mixed $value): array
    {
        \assert(\is_array($value) && array_is_list($value));

        return array_map(static function (mixed $line): array {
            \assert(\is_array($line) && \is_string($line['variantId'] ?? null) && \is_int($line['quantity'] ?? null));

            return ['variantId' => $line['variantId'], 'quantity' => $line['quantity']];
        }, $value);
    }

    /**
     * The object as validated by the payload mapping (BillingDetailsFormat): strings, `nip` a string or none; other
     * keys are dropped.
     *
     * @return array{type: string, name: string, nip: ?string, street: string, postalCode: string, city: string}|null
     */
    public static function billingDetails(mixed $value): ?array
    {
        if (null === $value) {
            return null;
        }
        \assert(\is_array($value));
        $nip = $value['nip'] ?? null;
        \assert(\is_string($value['type']) && \is_string($value['name']) && \is_string($value['street']) && \is_string($value['postalCode']) && \is_string($value['city']) && (null === $nip || \is_string($nip)));

        return ['type' => $value['type'], 'name' => $value['name'], 'nip' => $nip, 'street' => $value['street'], 'postalCode' => $value['postalCode'], 'city' => $value['city']];
    }

    /**
     * The OrderView schema of the specification (nelmio_api_doc.yaml), `placedAt` and `paymentDeadline` in RFC 3339
     * and UTC; `accessToken` only for a guest (null for a customer).
     *
     * @return array<string, mixed>
     */
    private static function body(OrderView $order): array
    {
        return [
            'orderId' => $order->orderId,
            'number' => $order->number,
            'status' => $order->status,
            'email' => $order->email,
            'fullName' => $order->fullName,
            'phone' => $order->phone,
            'shippingAddress' => OrderLineJson::shippingAddress($order->shippingAddress),
            'pickupPoint' => OrderLineJson::pickupPoint($order->pickupPoint),
            'lines' => array_map(OrderLineJson::line(...), $order->lines),
            'discount' => OrderLineJson::discount($order->discount),
            'cartPromotion' => OrderLineJson::cartPromotion($order->cartPromotion),
            'freeDelivery' => OrderLineJson::cartPromotion($order->freeDelivery),
            'delivery' => OrderLineJson::delivery($order->delivery),
            'shipment' => OrderLineJson::shipment($order->shipment),
            'totals' => [
                'net' => $order->totals->net,
                'vat' => $order->totals->vat,
                'gross' => $order->totals->gross,
                'currency' => $order->totals->currency,
            ],
            'placedAt' => self::utc($order->placedAt),
            'paymentDeadline' => self::utc($order->paymentDeadline),
            'accessToken' => $order->accessToken,
        ];
    }

    private static function utc(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
