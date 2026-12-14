<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Event\IntegrationEvents;
use App\Ordering\Application\Port\CartLineToOrder;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\CustomerSummaries;
use App\Ordering\Application\Port\DiscountCodeRedemptions;
use App\Ordering\Application\Port\OrderAddressBook;
use App\Ordering\Application\Port\OrderCart;
use App\Ordering\Application\Port\OrderCatalog;
use App\Ordering\Application\Port\OrderDeliveryQuotes;
use App\Ordering\Application\Port\OrderNumbers;
use App\Ordering\Application\Port\OrderPrices;
use App\Ordering\Application\Port\OrderQuote;
use App\Ordering\Application\Port\QuotedDeliveryMethod;
use App\Ordering\Application\Port\StockReservations;
use App\Ordering\Application\Port\UnpaidOrderExpiry;
use App\Ordering\Application\UnpaidOrderLimit;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\AccessToken;
use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\CartContentChanged;
use App\Ordering\Domain\CartEmpty;
use App\Ordering\Domain\CartNotOrderable;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\DeliveryMethodUnavailable;
use App\Ordering\Domain\DiscountCodeRejected;
use App\Ordering\Domain\DiscountCodeText;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\ExpectedLines;
use App\Ordering\Domain\GuestOrderSize;
use App\Ordering\Domain\GuestOrderTooLarge;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\IdempotencyKeyReused;
use App\Ordering\Domain\InsufficientStockForOrder;
use App\Ordering\Domain\InvalidBillingDetails;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderDelivery;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderLine;
use App\Ordering\Domain\OrderPickupPoint;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderTotalChanged;
use App\Ordering\Domain\OrderTotals;
use App\Ordering\Domain\RequestFingerprint;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\Domain\TooManyUnpaidOrders;
use App\Ordering\Domain\UnpaidOrderIdentity;
use App\Ordering\Domain\UuidFormat;
use App\Ordering\Domain\VariantId;
use App\Shared\Domain\Event\DomainEventPublisher;
use App\Shared\Domain\Exception\NotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Places an order in the one transaction of command.bus: the cart lock, the copies of the quote and the names, the
 * usage of the discount code, the reservation, the order with its OrderPlaced in the outbox, its delayed
 * ExpireUnpaidOrder (due five minutes after the payment deadline), its claim of the limit of unpaid orders and, for an
 * order of a customer, its addition to the customer summary are written together or not at all. A replay schedules nothing, records no second usage and adds
 * nothing to the customer. The commands of Cart, Pricing and Inventory run nested in this
 * transaction (through the ports); their exceptions are never caught to go on writing: Inventory's shortage becomes
 * InsufficientStockForOrder and a rejection of the code DiscountCodeRejected of Ordering, both thrown on, every other
 * one is thrown as is.
 *
 * The steps follow the specification ("Złożenie zamówienia"): the replay check before the cart lock (so a replay
 * works also once the guest cart expired or was merged), the lock, the replay check under the lock (a concurrent
 * request with the same key may have placed the order meanwhile), the copies from one quote of Pricing with the code
 * (a rejected code is refused before the total is compared; the lines of the cart are compared with the expected
 * lines right after the empty cart, under the lock of the cart, then the size of a guest order is checked, then the
 * limit of unpaid orders under the locks of the address and of the identity, before the quote),
 * the delivery (docs/features/delivery/spec.md, W5: the chosen method quoted by Delivery for the goods after the
 * discount, refused when unknown or not active, its cost split over the VAT rates of the lines by Pricing; reads
 * without locks), the total after the discount with the delivery, the order id and the usage of the code (Pricing locks a code with a limit: the locks
 * are taken cart, address, identity, code, stock), the number, the cleared
 * cart, the reservation (the stock rows stay locked as briefly as possible) and the order last (so the flush of the
 * nested commands writes nothing of Ordering).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class PlaceOrderHandler
{
    public function __construct(
        private OrderRepository $orders,
        private OrderCart $cart,
        private OrderPrices $prices,
        private DiscountCodeRedemptions $redemptions,
        private OrderCatalog $catalog,
        private StockReservations $reservations,
        private OrderNumbers $numbers,
        private UnpaidOrderExpiry $expiry,
        private DomainEventPublisher $events,
        private Clock $clock,
        private CustomerSummaries $customers,
        private UnpaidOrderLimit $unpaidOrders,
        private OrderDeliveryQuotes $deliveries,
        private OrderAddressBook $addressBook,
    ) {
    }

    /**
     * @throws InvalidOrderInput
     * @throws InvalidBillingDetails
     * @throws NotFound                  the guest cart is not available (from Cart)
     * @throws IdempotencyKeyReused
     * @throws CartEmpty
     * @throws CartContentChanged        the lines of the cart are not the expected ones, refused before the limits and the quote
     * @throws GuestOrderTooLarge        a guest cart over the size of a guest order, refused before the quote
     * @throws TooManyUnpaidOrders       the address, the email of the guest or the account has its limit of unpaid orders
     * @throws CartNotOrderable
     * @throws DiscountCodeRejected      in the quote, or when its usage is recorded
     * @throws DeliveryMethodUnavailable
     * @throws OrderTotalChanged
     * @throws InsufficientStockForOrder
     */
    public function __invoke(PlaceOrder $command): PlacedOrder
    {
        $key = IdempotencyKey::fromString($command->idempotencyKey);
        $contact = Contact::of(EmailAddress::fromString($command->email), $command->fullName, $command->phone);
        $pickupPointId = null === $command->pickupPointId ? null : self::pickupPointId($command->pickupPointId);
        if (null !== $pickupPointId && (null !== $command->street || null !== $command->postalCode || null !== $command->city)) {
            throw InvalidOrderInput::addressWithPickupPoint();
        }
        $address = null === $pickupPointId ? ShippingAddress::inPoland($command->street ?? '', $command->postalCode ?? '', $command->city ?? '') : null;
        $code = DiscountCodeText::normalised($command->discountCode);
        $deliveryMethodId = self::deliveryMethodId($command->deliveryMethodId);
        $expectedLines = ExpectedLines::of($command->expectedLines);
        $billing = null === $command->billingDetails ? null : BillingDetails::of(...$command->billingDetails);
        if (null !== $pickupPointId && null === $billing) {
            throw InvalidOrderInput::billingForPickupPoint();
        }
        $owner = $command->cart->owner();
        // Saving the address needs an account and an address (docs/features/checkout-delivery/spec.md, D3).
        $saveAddress = $command->saveAddress && !$owner->isGuest() && null !== $address;
        $fingerprint = RequestFingerprint::of($command->cart->normalised(), $contact, $address, $command->expectedTotalGross, $code, $deliveryMethodId, $expectedLines, $billing, $pickupPointId, $saveAddress);

        $earlier = $this->orders->findByIdempotencyKey($key);
        if (null !== $earlier && $earlier->isReplayOf($fingerprint)) {
            return new PlacedOrder(OrderView::of($earlier), true);
        }

        $cartLines = $this->cart->lockForOrder($command->cart);

        $earlier = $this->orders->findByIdempotencyKey($key);
        if (null !== $earlier) {
            if (!$earlier->isReplayOf($fingerprint)) {
                throw new IdempotencyKeyReused();
            }

            return new PlacedOrder(OrderView::of($earlier), true);
        }

        if ([] === $cartLines) {
            throw new CartEmpty();
        }
        if (!$expectedLines->matches(array_map(static fn (CartLineToOrder $line): array => [$line->variantId, $line->quantity], $cartLines))) {
            throw new CartContentChanged();
        }
        if ($owner->isGuest()) {
            GuestOrderSize::ensureWithin(array_map(static fn (CartLineToOrder $line): int => $line->quantity, $cartLines));
        }
        $identity = UnpaidOrderIdentity::of($owner, $contact->email());
        $this->unpaidOrders->ensureRoomFor($command->clientAddress, $identity);

        $method = $this->deliveries->method($deliveryMethodId) ?? throw new DeliveryMethodUnavailable();
        $quote = $this->prices->quote($cartLines, $code, $method);
        $lines = $this->copies($cartLines, $quote);
        // A refused code fails the order; a valid code that does not apply to this cart (R10) is left unused.
        if (null !== $quote->rejection && $quote->rejection->refusesOrder) {
            throw DiscountCodeRejected::of($quote->rejection->type, $quote->rejection->detail, $quote->rejection->minimumOrderGross);
        }
        [$delivery, $toPickupPoint] = $this->delivery($method, $quote->deliveryGross ?? $method->priceGross, $lines);
        if ($toPickupPoint !== (null !== $pickupPointId)) {
            throw InvalidOrderInput::deliveryKind();
        }
        $pickupPoint = null === $pickupPointId ? null : $this->pickupPoint($pickupPointId);
        if (OrderTotals::of($lines, $delivery)->gross()->amount() !== $command->expectedTotalGross) {
            throw new OrderTotalChanged();
        }

        $id = OrderId::fromString(Uuid::v7()->toRfc4122());
        if (null !== $quote->discountCodeId) {
            $this->redemptions->redeem($quote->discountCodeId, $id, $quote->subtotalGross);
        }
        $number = $this->numbers->next();
        $this->cart->clearAfterOrder($command->cart);
        $this->reservations->reserve($id, $cartLines);

        // The last nested write and the last lock (the book of the customer), so the order is saved after it.
        $customerId = $owner->customerId();
        if (null !== $customerId && $saveAddress) {
            $this->addressBook->save($customerId, $contact->fullName(), $contact->phone(), $address->street(), $address->postalCode(), $address->city());
        }

        $order = Order::place($id, $number, $owner, $owner->isGuest() ? self::newAccessToken() : null, $contact, $address, $lines, $quote->discount, $delivery, $key, $fingerprint, $this->clock->now(), $billing, $pickupPoint, $quote->cartPromotion, $quote->freeDelivery);
        $this->orders->add($order);
        $this->unpaidOrders->claim($order->id(), $command->clientAddress, $identity, $order->expiryDueAt());
        $this->events->publish(...IntegrationEvents::translate($order->releaseEvents()));
        $this->expiry->schedule($order->id(), $order->expiryDueAt());
        if (null !== $customerId) {
            $this->customers->addOrder($customerId, $order->id(), $order->contact(), $order->placedAt());
        }

        return new PlacedOrder(OrderView::of($order), false);
    }

    /**
     * @return string the UUID in lower case
     *
     * @throws InvalidOrderInput
     */
    private static function deliveryMethodId(string $value): string
    {
        try {
            return UuidFormat::normalise($value, 'The id of a delivery method');
        } catch (\InvalidArgumentException) {
            throw InvalidOrderInput::deliveryMethod();
        }
    }

    /**
     * @return string the UUID in lower case
     *
     * @throws InvalidOrderInput
     */
    private static function pickupPointId(string $value): string
    {
        try {
            return UuidFormat::normalise($value, 'The id of a pickup point');
        } catch (\InvalidArgumentException) {
            throw InvalidOrderInput::pickupPoint();
        }
    }

    /**
     * The copy of the current point (D9).
     *
     * @throws InvalidOrderInput an unknown point
     */
    private function pickupPoint(string $id): OrderPickupPoint
    {
        $point = $this->deliveries->pickupPoint($id) ?? throw InvalidOrderInput::pickupPoint();

        return OrderPickupPoint::of($point['code'], $point['name'], $point['street'], $point['postalCode'], $point['city'], $point['openingHours']);
    }

    /**
     * The chosen method at the cost of the quote (its threshold against the goods before the cart discount and the
     * code, a free delivery promotion; R11-R13), split over the VAT rates of the lines after the discounts; a free
     * delivery has nothing to split.
     *
     * @param list<OrderLine> $lines
     *
     * @return array{OrderDelivery, bool} the delivery and whether the method delivers to a pickup point
     */
    private function delivery(QuotedDeliveryMethod $method, int $costGross, array $lines): array
    {
        $goods = OrderTotals::of($lines, null)->goodsGross();
        $goodsByRate = [];
        foreach ($lines as $line) {
            $rate = $line->unitPrice()->vatRateBp();
            $goodsByRate[$rate] = ($goodsByRate[$rate] ?? 0) + $line->lineGross()->amount();
        }
        $shares = 0 === $costGross ? [] : $this->prices->deliveryShares($costGross, $goodsByRate);

        return [OrderDelivery::of($method->methodId, $method->name, $method->trackingUrlTemplate, $costGross, $shares, $goods->currency()), $method->toPickupPoint];
    }

    /**
     * 32 random bytes in base64url without padding: the guest's key to the order, like the id of a guest cart.
     */
    private static function newAccessToken(): AccessToken
    {
        return AccessToken::fromString(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
    }

    /**
     * The lines of the order in the order of the cart, with the values of the quote and the current names (Catalog
     * asked once).
     *
     * @param non-empty-list<CartLineToOrder> $cartLines
     *
     * @return list<OrderLine>
     *
     * @throws CartNotOrderable a variant without a current price or unknown to Catalog
     */
    private function copies(array $cartLines, OrderQuote $quote): array
    {
        $variants = $this->catalog->variants(array_map(static fn (CartLineToOrder $line): VariantId => $line->variantId, $cartLines));

        $lines = [];
        foreach ($cartLines as $cartLine) {
            $key = $cartLine->variantId->toString();
            $quoted = $quote->lines[$key] ?? null;
            $variant = $variants[$key] ?? null;
            if (null === $quoted || null === $variant) {
                throw new CartNotOrderable();
            }
            $lines[] = OrderLine::of($cartLine->variantId, $variant->productId, $variant->productName, $variant->variantLabel, $cartLine->quantity, $quoted->unitPrice, $quoted->amounts, $quoted->promotion, $variant->sku);
        }

        return $lines;
    }
}
