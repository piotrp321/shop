<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use App\Catalog\Domain\Product\VariantValues;
use App\DemoData\Accounts\AccountGenerator;
use App\DemoData\Accounts\GeneratedAccount;
use App\DemoData\Accounts\Person;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Catalog\ProductGenerator;
use App\DemoData\Catalog\ProductSpec;
use App\DemoData\Catalog\VariantSpec;
use App\DemoData\Identity\DemoUuid;
use App\DemoData\Identity\StaffPlan;
use App\DemoData\Pricing\DiscountCodePlan;
use App\DemoData\Pricing\DiscountCodeSpec;
use App\DemoData\Pricing\PriceGenerator;
use App\DemoData\Pricing\PriceTimeline;
use App\DemoData\Pricing\PromotionIndex;
use App\DemoData\Pricing\PromotionPlanner;
use App\DemoData\Pricing\PromotionSpec;
use App\DemoData\Pricing\UnitPrice;
use App\DemoData\Profile\RunContext;
use App\DemoData\Random\Prng;
use App\Ordering\Domain\AccessToken;
use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\Currency;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\LineAmounts;
use App\Ordering\Domain\OrderNumber;
use App\Ordering\Domain\OrderPickupPoint;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\PaymentState;
use App\Ordering\Domain\PromotionCopy;
use App\Ordering\Domain\RequestFingerprint;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\Domain\TrackingNumber;
use App\Pricing\Domain\Basket\BasketQuote;
use App\Pricing\Domain\Basket\DeliveryCostSplit;
use App\Pricing\Domain\Money\Currency as PricingCurrency;
use App\Pricing\Domain\Money\Money;
use App\Pricing\Domain\Price\PriceBreakdown;
use Symfony\Component\Uid\Uuid;

/**
 * The orders of the three years before the anchor (spec: "Zamówienia", "Historia działań", "Identyfikatory, czas
 * i determinizm"; P7, P8). An order has a global index i; a part is a contiguous range of indexes with a stream of its
 * own (`order`, part), so the orders do not depend on the other parts or on the number of processes. The placement time
 * is OrderTraffic of i and the number R-<first value of the sequence + i> (OrderNumber).
 *
 * An order draws its owner (about 60% customers of the generated accounts with a long tail of orders per customer, the
 * contact and address of the account; 40% guests with an address of their own and the e-mail
 * `<first>.<last>.g<number>@example.*`), 1 to 4 lines of 1 to 3 units of variants of products published before the
 * placement (popular products likelier, by Pareto: a fifth of the products takes about four fifths of the draws; among
 * a few candidates the season of the department decides), and about 10% a historical code valid then. The unit price is
 * the effective price of the variant at the placement (PriceTimeline) with the copy of its promotion; the discount of
 * the code and its split over the lines are the rules of the quote of Pricing (BasketQuote), the amounts of a line its
 * PriceBreakdown, checked by LineAmounts of Ordering.
 *
 * The status follows the age (P8: no order is new): about 4% expire unpaid (cancelled by the system 35 minutes after the
 * placement, the usage of the code released), the others are paid by the system within 25 minutes (a succeeded
 * payment of the total), about 2% are then cancelled by staff before shipping, the rest shipped and delivered by staff.
 * A cancellation by staff has a refund of the total due 14 days later. After the delivery (afterSale, from the stream
 * `return-request`): about 4.5% of the delivered orders are returned, most whole, 30% a part of the pieces first and half
 * of those the rest later; a share of the others has a request of one piece, open while it waits for the decision,
 * rejected or accepted with its return. Every return has the refund Order::returnRefund() computes (the value of the
 * pieces returned after it less before it, the delivery with the return that closes every piece), due 14 days later and
 * settled by staff 1 hour to 24 days after the return (so about five of twelve late), and about 95% are restocked
 * by the warehouse (the pieces of a withdrawal, none of a complaint); the order is `returned` only when every piece came
 * back. About 25% of the orders cancelled for the deadline get a payment executed after it and 1% of the paid ones a
 * second payment, both marked for a refund by Payment and refunded 1 hour to 30 days later. A step that would come after the anchor does
 * not happen. The staff members have the roles that may do the step (order-management P6: ship, deliver and restock
 * admin or warehouse, cancel, return, decide a request and settle a refund admin or support).
 *
 * The guest access token and the idempotency keys of the order and the payment are random (random_bytes), never from
 * the seed, which is public: an order cannot be read or placed again from a value computed from the seed.
 *
 * Every order has a delivery as PlaceOrder copies it (DeliveryMethods: the active methods of
 * fixtures/delivery-methods.yaml by their `orderShare`): the cost of the method (0 from its threshold, compared
 * with the goods before the code), split over the VAT rates of the goods by DeliveryCostSplit and added to the totals,
 * so the payment, the refunds and the invoice follow it.
 * An order to a pickup point has a generated point in the city of the contact and its billing details instead of a
 * shipping address; a shipped order of a method with a tracking template has a tracking number. The draws of the delivery
 * have a stream of their own (`order-delivery`), so the rest of the order is as it was without them. The payment state is
 * the one Order::paymentState() derives (paymentStateOf), the SKU of a line the one of its variant.
 *
 * The catalog the lines take is computed, not read: a product is ProductGenerator::product of its index, the timeline of
 * a variant PriceGenerator::forProduct over the promotions of the plan (PromotionPlanner), the same functions the products
 * step writes its rows from, so the lines hold exactly what the tables hold, and the step needs no table of the catalog.
 * A part keeps the products and the timelines it computed, until the part is done.
 */
final class OrderGenerator
{
    public const string STREAM = 'order';
    /** The draws of the requests have a stream of their own, so the orders stay as they were without them. */
    public const string REQUEST_STREAM = 'return-request';
    /** The draws of the delivery (method, pickup point, tracking number) have a stream of their own too. */
    public const string DELIVERY_STREAM = 'order-delivery';
    public const float GUEST_SHARE = 0.40;
    public const float CODE_SHARE = 0.10;
    private const float TIMEOUT_SHARE = 0.04;
    private const float STAFF_CANCEL_SHARE = 0.02;
    /** Of the delivered orders, the share returned (a sports shop: about one order in ten). */
    private const float RETURN_SHARE = 0.10;
    /** 1, 2, 3 or 4 lines. */
    private const array LINE_WEIGHTS = [60, 25, 10, 5];
    /** 1, 2 or 3 units. */
    private const array QUANTITY_WEIGHTS = [80, 15, 5];
    private const int CANDIDATES = 4;
    private const float HOT_SHARE = 0.8;
    private const int HOT_EVERY = 5;
    private const int HOT_TRIES = 16;
    /** The first products, published before the first order: the last resort of a line whose candidates are not orderable. */
    private const int FALLBACK_PRODUCTS = 8;
    /** The customers by tier: the share of the customer orders and the share of the customers they go to. */
    private const array CUSTOMER_TIERS = [[0.7, 1.0], [0.2, 0.02], [0.1, 0.002]];
    private const int PERMUTATION_PRIME = 1_000_003;
    private const array PROVIDERS = ['demo-transfer', 'demo-card'];
    /** Order::PAYMENT_TIME, and the expiry Order::DELIVERY_WINDOW after the deadline (a test compares them). */
    private const int PAYMENT_SECONDS = 1_800;
    private const int EXPIRY_SECONDS = 2_100;
    /** Order::REFUND_TIME (a test compares them). */
    private const int REFUND_SECONDS = 14 * 86_400;
    /** Of the delivered orders not returned, the share with a request of one piece in the window of the anchor. */
    private const float REQUEST_SHARE = 0.04;
    /** Of the returned orders with more than one piece, the share returning a part first, and of those the share returning the rest later. */
    private const float PARTIAL_SHARE = 0.30;
    private const float SECOND_SHARE = 0.50;
    /** Of the requests, the share decided in 5 to 60 days instead of 1 hour to 4 days (so some complaints pass the term of art. 7a, some still open at the anchor). */
    private const float SLOW_DECISION_SHARE = 0.20;
    private const float RESTOCK_SHARE = 0.95;
    /** Of the orders cancelled for the deadline, the share paid after it; of the paid ones, the share paid twice. */
    private const float LATE_PAYMENT_SHARE = 0.25;
    private const float DUPLICATE_SHARE = 0.01;
    private const float COMPLAINT_SHARE = 0.30;
    private const float REJECT_SHARE = 0.40;
    /** The windows of self-service (D3) with a margin for the end of the day in Europe/Warsaw. */
    private const int WITHDRAWAL_SECONDS = 13 * 86_400;
    private const int COMPLAINT_SECONDS = 720 * 86_400;
    private const array WITHDRAWAL_REASONS = [null, 'changed_mind', 'wrong_size', 'not_as_expected', 'other'];
    /** The complaints with the description the customer gives (required, from 10 characters). */
    private const array COMPLAINTS = [
        ['damaged', 'Paczka dotarła zgnieciona, produkt ma pęknięcie.'],
        ['defective', 'Produkt przestał działać po kilku dniach.'],
        ['not_as_described', 'Wymiary różnią się od podanych w opisie.'],
        ['wrong_item', 'W paczce był inny wariant niż zamówiony.'],
        ['other', 'Brakuje elementu z zestawu.'],
    ];
    private const array REJECTION_REASONS = [
        'Uszkodzenie powstało w trakcie użytkowania.',
        'Nie stwierdziliśmy wady produktu.',
        'Produkt nosi ślady używania.',
    ];
    private const array POINT_STREETS = ['ul. Mickiewicza', 'ul. Kościuszki', 'ul. Sienkiewicza', 'ul. Polna', 'ul. Parkowa', 'ul. Kolejowa', 'al. Niepodległości', 'ul. 3 Maja'];
    private const array POINT_HOURS = ['całodobowo', 'pn.–pt. 8:00–20:00, sob. 9:00–15:00', 'pn.–sob. 7:00–22:00'];
    private const array DELAYS = [
        'pay' => [60, 1_500],
        'cancel' => [3_600, 129_600],
        'ship' => [7_200, 259_200],
        'deliver' => [86_400, 345_600],
        'return' => [86_400, 1_209_600],
        // From the cancellation or the return: within the 14 days of the term for about seven of twelve, so some refunds
        // near the anchor are past their term.
        'settle' => [3_600, 24 * 86_400],
    ];

    private OrderTraffic $traffic;
    private AccountGenerator $accounts;
    /** @var non-empty-list<int> */
    private array $shippers;
    /** @var non-empty-list<int> */
    private array $service;
    /** @var list<DiscountCodeSpec> */
    private array $codes;
    /** @var array<string, int> the most usages of a code with a limit one part may make, by the id of the code */
    private array $partLimits = [];
    private float $codeChance;
    private int $anchor;
    /** @var array<int, ProductSpec> the products the part took, by index */
    private array $specs = [];
    /** @var array<string, PriceTimeline> their timelines, by the id of the variant */
    private array $timelines = [];
    private ?Prng $requests = null;
    private ?Prng $deliveryDraws = null;
    private CompanyBuyers $companies;

    public function __construct(
        private readonly string $namespace,
        \DateTimeImmutable $anchor,
        private readonly int $orders,
        private readonly int $customers,
        int $staff,
        private readonly int $partSize,
        private readonly ProductGenerator $products,
        private readonly PriceGenerator $prices,
        private readonly PromotionIndex $promotions,
        PersonDictionaries $people,
        DiscountCodePlan $codes,
        private readonly DeliveryMethods $deliveries,
    ) {
        if ($orders < 1 || $customers < 1 || $staff < 1) {
            throw new \InvalidArgumentException('The orders need at least one order, customer and staff member.');
        }
        $this->anchor = $anchor->getTimestamp();
        $this->traffic = new OrderTraffic($anchor, $orders);
        $this->accounts = new AccountGenerator($namespace, $people);
        $this->companies = new CompanyBuyers($namespace);
        // The actors of the history hold the permission of the operation: the staff who ship, deliver and restock, and the
        // staff who cancel, take returns and settle refunds. Number 1 is an administrator (StaffPlan), so both lists hold at least it.
        $plan = $this->accounts->plan();
        $shippers = $plan->numbersWith($staff, [StaffPlan::FULFIL, StaffPlan::RESTOCK]);
        \assert([] !== $shippers);
        $this->shippers = $shippers;
        $service = $plan->numbersWith($staff, [StaffPlan::CANCEL, StaffPlan::RETURN, StaffPlan::REFUNDS]);
        \assert([] !== $service);
        $this->service = $service;

        $this->codes = $codes->codes();
        $covered = 0;
        foreach ($this->codes as $code) {
            [$first, $last] = $this->indexesOf($code);
            $covered += $last - $first;
            if (null !== $code->usageLimit) {
                $parts = $last > $first ? intdiv($last - 1, $partSize) - intdiv($first, $partSize) + 1 : 1;
                $this->partLimits[$code->id] = intdiv($code->usageLimit->value(), $parts);
            }
        }
        // The codes cover part of the history: the chance inside a code makes about CODE_SHARE of all orders.
        $this->codeChance = 0 === $covered ? 0.0 : min(1.0, self::CODE_SHARE * $orders / $covered);
    }

    /**
     * @param array<string, string> $deliveryMethodIds the ids of the delivery methods of the shop by lower-case name (the
     *                                                 loader reads them); the others get an id of the seed
     */
    public static function forRun(Dictionaries $dictionaries, PersonDictionaries $people, RunContext $context, array $deliveryMethodIds = []): self
    {
        return new self(
            $context->namespace,
            $context->anchor,
            $context->profile->orders,
            $context->profile->customers,
            $context->profile->staff,
            $context->partSize,
            new ProductGenerator($dictionaries, $context->namespace, $context->anchor, $context->profile->products, $context->partSize, withContent: false),
            new PriceGenerator($dictionaries, $context->namespace, $context->anchor, $context->profile->staff, $people),
            PromotionIndex::of(PromotionPlanner::forRun($dictionaries, $context)->plan(), $dictionaries, $context->namespace),
            $people,
            new DiscountCodePlan($context->namespace, $context->anchor),
            DeliveryMethods::fromFile($dictionaries->deliveryMethodsFile(), $context->namespace, $deliveryMethodIds),
        );
    }

    public function parts(): int
    {
        return intdiv($this->orders + $this->partSize - 1, $this->partSize);
    }

    /**
     * The orders of the part, in the order of their indexes.
     *
     * @return list<OrderSpec>
     *
     * @throws \RuntimeException when an order finds no product it may take
     */
    public function part(int $part): array
    {
        $first = $part * $this->partSize;
        $last = min($first + $this->partSize, $this->orders);
        if ($first >= $last) {
            return [];
        }
        $prng = Prng::forPart($this->namespace, self::STREAM, $part);
        $this->requests = Prng::forPart($this->namespace, self::REQUEST_STREAM, $part);
        $this->deliveryDraws = Prng::forPart($this->namespace, self::DELIVERY_STREAM, $part);
        $this->specs = [];
        $this->timelines = [];

        $uses = [];
        $orders = [];
        for ($index = $first; $index < $last; ++$index) {
            $draft = $this->draft($index, $prng);
            $lines = $this->chooseLines($draft);
            if ([] === $lines) {
                throw new \RuntimeException(\sprintf('The order %d has no orderable product.', $draft->index));
            }
            $orders[] = $this->order($draft, $lines, $uses);
        }
        $this->specs = [];
        $this->timelines = [];

        return $orders;
    }

    private function draft(int $index, Prng $prng): OrderDraft
    {
        $placedAt = $this->traffic->placedAt($index);
        $id = DemoUuid::v7($placedAt, $prng);
        $guest = $prng->chance(self::GUEST_SHARE);
        $tier = $prng->weighted(array_column(self::CUSTOMER_TIERS, 0));
        $rank = (int) floor($prng->float() * max(1, (int) ceil($this->customers * self::CUSTOMER_TIERS[$tier][1])));

        $published = max(1, $this->products->publishedBy($placedAt));
        $lines = [];
        $count = 1 + $prng->weighted(self::LINE_WEIGHTS);
        for ($line = 0; $line < $count; ++$line) {
            $candidates = [];
            for ($candidate = 0; $candidate < self::CANDIDATES; ++$candidate) {
                $candidates[] = $this->popularProduct($published, $prng);
            }
            $lines[] = new LineDraft($candidates, $prng->float(), $prng->float(), 1 + $prng->weighted(self::QUANTITY_WEIGHTS), DemoUuid::v7($placedAt, $prng));
        }

        $codeDraw = $prng->float();
        $provider = $prng->pick(self::PROVIDERS);
        $outcome = $prng->float();
        $returnDraw = $prng->float();
        $delays = [
            'pay' => $prng->int(...self::DELAYS['pay']),
            'cancel' => $prng->int(...self::DELAYS['cancel']),
            'ship' => $prng->int(...self::DELAYS['ship']),
            'deliver' => $prng->int(...self::DELAYS['deliver']),
            'return' => $prng->int(...self::DELAYS['return']),
            'settle' => $prng->int(...self::DELAYS['settle']),
        ];
        $staff = [
            'ship' => self::actor($prng, $this->shippers),
            'deliver' => self::actor($prng, $this->shippers),
            'cancel' => self::actor($prng, $this->service),
            'return' => self::actor($prng, $this->service),
            'settle' => self::actor($prng, $this->service),
        ];
        $paymentId = DemoUuid::v7($placedAt->modify(\sprintf('+%d seconds', $delays['pay'])), $prng);
        $usageId = DemoUuid::v7($placedAt, $prng);

        return new OrderDraft($index, $placedAt, $id, $guest ? null : $this->customerOf($rank), $lines, $codeDraw, $provider, $outcome, $returnDraw, $delays, $staff, $paymentId, $usageId);
    }

    /**
     * A product of the first `published` (all published by then unless drafts): a hot one (a fifth of the products, by
     * a hash of the index, stable over time) with the chance HOT_SHARE, else a cold one.
     */
    private function popularProduct(int $published, Prng $prng): int
    {
        $hot = $prng->chance(self::HOT_SHARE);
        $index = 0;
        for ($try = 0; $try < self::HOT_TRIES; ++$try) {
            $index = $prng->int(0, $published - 1);
            if (self::isHot($index) === $hot) {
                break;
            }
        }

        return $index;
    }

    private static function isHot(int $index): bool
    {
        return 0 === (($index * 2_654_435_761) & 0xFFFFFFFF) % self::HOT_EVERY;
    }

    /**
     * The customer number of a rank: the ranks of a tier are the first ones of a fixed permutation of the customers,
     * so the few customers of the small tiers get most of their orders.
     */
    private function customerOf(int $rank): int
    {
        $prime = 0 === $this->customers % self::PERMUTATION_PRIME ? 999_983 : self::PERMUTATION_PRIME;

        return 1 + ($rank * $prime) % $this->customers;
    }

    /**
     * @return list<array{ProductSpec, VariantSpec, LineDraft}>
     */
    private function chooseLines(OrderDraft $draft): array
    {
        $lines = [];
        $taken = [];
        foreach ($draft->lines as $line) {
            $orderable = $this->orderable($line->candidates, $draft->placedAt);
            if ([] === $orderable) {
                $orderable = \array_slice($this->orderable(array_keys(array_fill(0, min(self::FALLBACK_PRODUCTS, $this->products->count()), true)), $draft->placedAt), 0, 1);
            }
            if ([] === $orderable) {
                continue;
            }
            $weights = array_map(static fn (array $candidate): float => OrderTraffic::departmentWeight($candidate[1], $draft->placedAt), $orderable);
            $product = $this->product($orderable[self::choose($weights, $line->seasonDraw)][0]);
            $variant = $product->variants[min(\count($product->variants) - 1, (int) floor($line->variantDraw * \count($product->variants)))];
            if (isset($taken[$variant->id])) {
                continue;
            }
            $taken[$variant->id] = true;
            $lines[] = [$product, $variant, $line];
        }

        return $lines;
    }

    /**
     * The candidates that are published before the moment, with their departments, decided by the first draws of
     * each product only (ProductGenerator::publication).
     *
     * @param list<int> $indexes
     *
     * @return list<array{int, string}> the index and the department of each
     */
    private function orderable(array $indexes, \DateTimeImmutable $at): array
    {
        $orderable = [];
        foreach ($indexes as $index) {
            $publication = $this->products->publication($index);
            if (null !== $publication['firstPublishedAt'] && $publication['firstPublishedAt'] < $at) {
                $orderable[] = [$index, $publication['type']->department()];
            }
        }

        return $orderable;
    }

    /**
     * A product taken by the part, with the timelines of its variants (computed once per part).
     */
    private function product(int $index): ProductSpec
    {
        if (isset($this->specs[$index])) {
            return $this->specs[$index];
        }
        $spec = $this->products->product($index);
        foreach ($this->prices->forProduct($spec, $this->promotions) as $position => $timeline) {
            $this->timelines[$spec->variants[$position]->id] = $timeline;
        }

        return $this->specs[$index] = $spec;
    }

    /**
     * @param non-empty-list<float> $weights
     */
    private static function choose(array $weights, float $draw): int
    {
        $point = $draw * array_sum($weights);
        foreach ($weights as $index => $weight) {
            $point -= $weight;
            if ($point < 0) {
                return $index;
            }
        }

        return \count($weights) - 1;
    }

    /**
     * @param list<array{ProductSpec, VariantSpec, LineDraft}> $lines
     * @param array<string, int>                               $uses  the usages of the codes with a limit made by the part so far
     */
    private function order(OrderDraft $draft, array $lines, array &$uses): OrderSpec
    {
        $at = $draft->placedAt;
        $prices = [];
        $values = [];
        foreach ($lines as [$product, $variant, $line]) {
            $price = $this->timelines[$variant->id]->effectiveAt($at)
                ?? throw new \RuntimeException(\sprintf('The variant %s has no price at %s.', $variant->id, $at->format(\DATE_ATOM)));
            $prices[] = $price;
            $values[] = $price->effective->amount() * $line->quantity;
        }
        $subtotal = array_sum($values);

        $code = $this->codeFor($draft, $subtotal, $prices, $uses);
        $discount = null === $code ? 0 : BasketQuote::discountOf($code->value, $subtotal);
        $shares = BasketQuote::allocate($values, $subtotal, $discount);

        $lineSpecs = [];
        $net = $vat = $gross = 0;
        foreach ($lines as $position => [$product, $variant, $line]) {
            $price = $prices[$position];
            $unit = PriceBreakdown::fromGross($price->effective, $price->rate);
            $breakdown = PriceBreakdown::ofLineGross(Money::of($values[$position] - $shares[$position], PricingCurrency::PLN), $price->rate);
            $amounts = LineAmounts::of($shares[$position], $breakdown->net()->amount(), $breakdown->vat()->amount(), $breakdown->gross()->amount(), Currency::PLN);
            $promotion = null === $price->promotion ? null : self::copyOf($price->promotion, $price->regular->amount());
            $lineSpecs[] = new OrderLineSpec(
                $line->id, $position, $variant->id, $product->id, $product->name, VariantValues::fromList($variant->values)->label(), $line->quantity,
                $unit->net()->amount(), $unit->vat()->amount(), $unit->gross()->amount(), $price->rate->basisPoints(), $product->taxClass,
                $amounts->net()->amount(), $amounts->vat()->amount(), $amounts->gross()->amount(), $amounts->discount()->amount(),
                $promotion?->promotionId(), $promotion?->name(), $promotion?->percentOff(), $promotion?->regularUnitGross()->amount(), $promotion?->amountOff(),
                $variant->sku,
            );
            $net += $amounts->net()->amount();
            $vat += $amounts->vat()->amount();
            $gross += $amounts->gross()->amount();
        }

        $number = OrderNumber::fromSequence(OrderNumber::FIRST + $draft->index);
        [$owner, $account, $person] = $this->owner($draft);
        $email = null === $account ? $person->email('g'.(OrderNumber::FIRST + $draft->index)) : (string) $account->email;
        $contact = Contact::of(EmailAddress::fromString($email), $person->fullName(), $person->phone);
        // A customer ships to one of its addresses (AccountGenerator::customerAddresses, picked by the number of the order), a guest to its own.
        $addresses = null === $draft->customer ? [['street' => $person->street, 'postalCode' => $person->postalCode, 'city' => $person->city]] : $this->accounts->customerAddresses($draft->customer, $person);
        $shipTo = $addresses[$draft->index % \count($addresses)];
        $address = ShippingAddress::inPoland($shipTo['street'], $shipTo['postalCode'], $shipTo['city']);
        // The pickup point and the billing details of a person are where the order goes; the company stays the one of the person.
        $recipient = new Person($person->firstName, $person->lastName, $person->female, $person->login, $person->emailDomain, $person->phone, $shipTo['street'], $shipTo['postalCode'], $shipTo['city']);
        $cart = null === $account ? 'guest:'.DemoUuid::v5($this->namespace, 'cart:'.$draft->index) : 'customer:'.$account->id;

        $company = null === $account ? $this->companies->ofGuest($draft->index, $person) : $this->companies->ofAccount($draft->customer ?? throw new \LogicException('A customer order has its customer.'), $person);
        $delivery = $this->delivery($lineSpecs, $subtotal, $recipient, $company);
        $net += $delivery->net;
        $vat += $delivery->vat;
        $gross += $delivery->gross;
        $pickupPointId = null === $delivery->pickupPoint ? null : DemoUuid::v5($this->namespace, 'pickup-point:'.$delivery->pickupPoint['code']);
        $billing = null === $delivery->billing ? null : BillingDetails::stored(...$delivery->billing);
        $fingerprint = RequestFingerprint::of($cart, $contact, null === $pickupPointId ? $address : null, $gross, $code?->code->toString(), $delivery->methodId, null, $billing, $pickupPointId);

        $cycle = $this->cycle($draft, $gross);
        $after = $this->afterSale($draft, $cycle, $lineSpecs, $delivery->gross, $gross);
        $cycle = $after['cycle'];
        $pendingReturns = \count(array_filter($after['returns'], static fn (ReturnSpec $return): bool => null === $return->refundCompletedAt));

        return new OrderSpec(
            $draft->index, $draft->id, $number->toString(), $cycle['status'], $owner, $account?->id,
            $contact->email()->toString(), $contact->fullName(), $contact->phone(), $address->street(), $address->postalCode(), $address->city(),
            $net, $vat, $gross,
            IdempotencyKey::fromString(Uuid::v4()->toRfc4122())->toString(),
            $fingerprint->toString(),
            $at, $at->modify(\sprintf('+%d seconds', self::PAYMENT_SECONDS)),
            null === $account ? AccessToken::fromString(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='))->toString() : null,
            $cycle['paidAt'], null === $cycle['paidAt'] ? null : $draft->paymentId,
            $cycle['cancelledAt'], $cycle['cancellationReason'], $cycle['shippedAt'], $cycle['deliveredAt'], $cycle['returnedAt'],
            $cycle['refundAmount'], $cycle['refundDueAt'], $cycle['refundCompletedAt'], $cycle['refundCompletedBy']?->id, $cycle['refundCompletedBy']?->username,
            $code?->code->toString(), $code?->value->kind()->value, $code?->value->value(), null === $code ? null : $discount,
            \count($cycle['history']) + (null === $cycle['refundCompletedAt'] ? 0 : 1) + $after['versions'],
            $lineSpecs,
            $cycle['history'],
            null === $cycle['paidAt'] ? null : new PaymentSpec(
                $draft->paymentId,
                $draft->provider,
                $gross,
                Uuid::v4()->toRfc4122(),
                // The fingerprint of Payment (RequestFingerprint::of of Payment, compared by a test): the order and the provider.
                hash('sha256', json_encode([$draft->id, $draft->provider], \JSON_THROW_ON_ERROR)),
                $at->modify(\sprintf('+%d seconds', intdiv($draft->delays['pay'], 2))),
                $cycle['paidAt'],
            ),
            null === $code ? null : new CodeUsageSpec($draft->usageId, $code->id, $at, 'payment_timeout' === $cycle['cancellationReason'] ? $cycle['cancelledAt'] : null),
            self::paymentStateOf($cycle['status'], $cycle['paidAt'], $cycle['refundAmount'], $cycle['refundCompletedAt'], \count($after['returns']), $pendingReturns)->value,
            self::tracked($delivery, null !== $cycle['shippedAt']),
            $after['returns'],
            $after['requests'],
            $after['payments'],
        );
    }

    /**
     * The delivery of the order: the method of the draw, its cost for the goods (the threshold against the goods before
     * the code) split over the VAT rates of the goods after the discounts, a pickup point in the city of the contact for
     * a method to a pickup point (with the billing details of the contact, as the checkout requires them) and a tracking
     * number candidate (tracked() keeps it for a shipped order of a method with a template). Every order draws the same
     * numbers.
     *
     * @param list<OrderLineSpec>                                                                                   $lines
     * @param array{type: string, name: string, nip: string, street: string, postalCode: string, city: string}|null $company the billing details of a company buyer, whatever the method
     */
    private function delivery(array $lines, int $subtotal, Person $person, ?array $company): DeliverySpec
    {
        $prng = $this->deliveryDraws ?? throw new \LogicException('A delivery is drawn in a part only.');
        $method = $this->deliveries->draw($prng);
        $pointNumber = $prng->int(1, 999);
        $street = $prng->pick(self::POINT_STREETS);
        $house = $prng->int(1, 120);
        $hours = $prng->pick(self::POINT_HOURS);
        $trackingNumber = \sprintf('PL%012d', $prng->int(0, 999_999_999_999));
        TrackingNumber::fromString($trackingNumber);

        $cost = $method->costFor($subtotal);
        $goodsByRate = [];
        foreach ($lines as $line) {
            $goodsByRate[$line->vatRateBp] = ($goodsByRate[$line->vatRateBp] ?? 0) + $line->lineGross;
        }
        $shares = [];
        $net = $vat = 0;
        if ($cost > 0) {
            foreach (DeliveryCostSplit::of($cost, $goodsByRate) as $share) {
                $shares[] = ['rateBp' => $share->rate()->basisPoints(), 'gross' => $share->gross()->amount(), 'net' => $share->net()->amount(), 'vat' => $share->vat()->amount()];
                $net += $share->net()->amount();
                $vat += $share->vat()->amount();
            }
        }

        $point = $billing = null;
        if ($method->toPickupPoint) {
            $code = self::cityCode($person->city).\sprintf('%03d', $pointNumber);
            $copy = OrderPickupPoint::of($code, 'Automat paczkowy '.$code, \sprintf('%s %d', $street, $house), $person->postalCode, $person->city, $hours);
            $point = ['code' => $copy->code(), 'name' => $copy->name(), 'street' => $copy->street(), 'postalCode' => $copy->postalCode(), 'city' => $copy->city(), 'openingHours' => $copy->openingHours()];
            $billing = ['type' => 'person', 'name' => $person->fullName(), 'nip' => null, 'street' => $person->street, 'postalCode' => $person->postalCode, 'city' => $person->city];
        }
        $billing = $company ?? $billing;

        return new DeliverySpec($method->id, $method->name, $method->trackingUrlTemplate, $cost, $net, $vat, $shares, $point, $billing, $trackingNumber);
    }

    /**
     * The delivery with its tracking number only when the order was shipped and its method has a template (a shipment of
     * a method without one is not followed).
     */
    private static function tracked(DeliverySpec $delivery, bool $shipped): DeliverySpec
    {
        if ($shipped && null !== $delivery->trackingUrlTemplate) {
            return $delivery;
        }

        return new DeliverySpec($delivery->methodId, $delivery->methodName, $delivery->trackingUrlTemplate, $delivery->gross, $delivery->net, $delivery->vat, $delivery->shares, $delivery->pickupPoint, $delivery->billing, null);
    }

    /**
     * The three letters of a city in capitals without the Polish letters: the first part of the code of a point.
     */
    private static function cityCode(string $city): string
    {
        $ascii = strtr($city, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z', 'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z']);

        return str_pad(strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', $ascii), 0, 3)), 3, 'X');
    }

    /**
     * Where the money of an order stands, by the rule of Order::paymentState() on what the cycle decided: a refund not
     * transferred (of a cancellation or of a return) first, then a new order waiting, then one never paid, then one with
     * nothing refunded, then the refunded one (cancelled or returned as a whole, every refund transferred).
     */
    public static function paymentStateOf(string $status, ?\DateTimeImmutable $paidAt, ?int $refundAmount, ?\DateTimeImmutable $refundCompletedAt, int $returns, int $pendingReturns): PaymentState
    {
        if ((null !== $refundAmount && null === $refundCompletedAt) || $pendingReturns > 0) {
            return PaymentState::RefundPending;
        }
        $status = OrderStatus::from($status);
        if (OrderStatus::New === $status) {
            return PaymentState::Awaiting;
        }
        if (null === $paidAt) {
            return PaymentState::Unpaid;
        }
        if (null === $refundAmount && 0 === $returns) {
            return PaymentState::Paid;
        }

        return OrderStatus::Cancelled === $status || OrderStatus::Returned === $status ? PaymentState::Refunded : PaymentState::PartiallyRefunded;
    }

    /**
     * What happens after the delivery (see the class): the returns, the requests and the payments Payment marks for a
     * refund, with the cycle the returns change (`returned` and its history once every piece came back) and the versions
     * of the order the steps add besides its history (a return not closing the order, a settled refund, a restock).
     * Every order draws the same numbers of the stream `return-request`, so one with nothing after the sale moves no
     * other.
     *
     * @param array{status: string, paidAt: ?\DateTimeImmutable, cancelledAt: ?\DateTimeImmutable, cancellationReason: ?string, shippedAt: ?\DateTimeImmutable, deliveredAt: ?\DateTimeImmutable, returnedAt: ?\DateTimeImmutable, refundAmount: ?int, refundDueAt: ?\DateTimeImmutable, refundCompletedAt: ?\DateTimeImmutable, refundCompletedBy: ?GeneratedAccount, history: list<StatusChangeSpec>} $cycle
     * @param list<OrderLineSpec>                                                                                                                                                                                                                                                                                                                                                                       $lines
     *
     * @return array{cycle: array{status: string, paidAt: ?\DateTimeImmutable, cancelledAt: ?\DateTimeImmutable, cancellationReason: ?string, shippedAt: ?\DateTimeImmutable, deliveredAt: ?\DateTimeImmutable, returnedAt: ?\DateTimeImmutable, refundAmount: ?int, refundDueAt: ?\DateTimeImmutable, refundCompletedAt: ?\DateTimeImmutable, refundCompletedBy: ?GeneratedAccount, history: list<StatusChangeSpec>}, returns: list<ReturnSpec>, requests: list<ReturnRequestSpec>, payments: list<PaymentSpec>, versions: int}
     */
    private function afterSale(OrderDraft $draft, array $cycle, array $lines, int $deliveryGross, int $gross): array
    {
        $prng = $this->requests ?? throw new \LogicException('A request is drawn in a part only.');
        $share = $prng->float();
        $complaintDraws = [$prng->float(), $prng->float()];
        $reasonDraws = [$prng->float(), $prng->float()];
        $leads = [$prng->int(3_600, 5 * 86_400), $prng->int(3_600, 5 * 86_400)];
        $offset = $prng->float();
        $lineDraw = $prng->float();
        $decision = $prng->float();
        $decideDelay = $prng->chance(self::SLOW_DECISION_SHARE) ? $prng->int(5 * 86_400, 60 * 86_400) : $prng->int(3_600, 4 * 86_400);
        $rejection = $prng->pick(self::REJECTION_REASONS);
        $shape = $prng->float();
        $second = $prng->float();
        $gap = $prng->int(2 * 86_400, 40 * 86_400);
        $settles = [$draft->delays['settle'], $prng->int(...self::DELAYS['settle'])];
        $restockDraws = [$prng->float(), $prng->float()];
        $restockDelays = [$prng->int(7_200, 4 * 86_400), $prng->int(7_200, 4 * 86_400)];
        $warehouse = $this->accounts->staff(self::actor($prng, $this->shippers));
        $late = $prng->float();
        $lateDelay = $prng->int(600, 3 * 86_400);
        $duplicate = $prng->float();
        $duplicateDelay = $prng->int(60, 1_800);
        $markDelay = $prng->int(3_600, 30 * 86_400);

        $staff = $this->accounts->staff($draft->staff['return']);
        $settler = $this->accounts->staff($draft->staff['settle']);
        $returns = [];
        $requests = [];
        $versions = 0;
        $returned = array_fill(0, \count($lines), 0);
        // A return of the pieces (by position) at the moment, from the request, as Order::registerReturn() records it.
        $register = function (array $pieces, int $at, string $requestId, int $k, bool $complaint) use (&$returns, &$versions, &$returned, &$cycle, $draft, $lines, $deliveryGross, $staff, $settler, $warehouse, $settles, $restockDraws, $restockDelays): string {
            /** @var array<int, int> $pieces */
            /** @var list<int> $returned */
            $sequence = \count($returns) + 1;
            $id = DemoUuid::v5($this->namespace, 'return:'.$draft->index.':'.$sequence);
            $refund = 0;
            $everything = true;
            $returnedLines = [];
            foreach ($lines as $position => $line) {
                $now = $pieces[$position] ?? 0;
                $refund += self::refundOf($line, $returned[$position] + $now) - self::refundOf($line, $returned[$position]);
                $returned[$position] += $now;
                $everything = $everything && $returned[$position] === $line->quantity;
                if ($now > 0) {
                    $returnedLines[] = ['variantId' => $line->variantId, 'quantity' => $now];
                }
            }
            $refund += $everything ? $deliveryGross : 0;
            $moment = new \DateTimeImmutable('@'.$at);
            $completed = $at + $settles[$k] < $this->anchor ? new \DateTimeImmutable('@'.($at + $settles[$k])) : null;
            $restocked = $restockDraws[$k] < self::RESTOCK_SHARE && $at + $restockDelays[$k] < $this->anchor ? new \DateTimeImmutable('@'.($at + $restockDelays[$k])) : null;
            $returns[] = new ReturnSpec(
                $id, $sequence, $moment, $staff->id, $staff->username, $returnedLines, $everything, $refund, $moment->modify(\sprintf('+%d seconds', self::REFUND_SECONDS)),
                $completed, null === $completed ? null : $settler->id, null === $completed ? null : $settler->username,
                $restocked, null === $restocked ? null : $warehouse->id, null === $restocked ? null : $warehouse->username,
                null === $restocked ? null : ($complaint ? [] : $returnedLines),
                $requestId,
            );
            $versions += ($everything ? 0 : 1) + (null === $completed ? 0 : 1) + (null === $restocked ? 0 : 1);
            if ($everything) {
                $history = $cycle['history'];
                $history[] = new StatusChangeSpec(\count($history), $cycle['status'], 'returned', $moment, 'staff', $staff->id, $staff->username);
                $cycle['history'] = $history;
                $cycle['status'] = 'returned';
                $cycle['returnedAt'] = $moment;
            }

            return $id;
        };
        $request = function (int $submitted, array $kind, array $pieces, string $status, ?int $decided, ?string $rejectionReason, ?string $returnId) use (&$requests, $draft, $lines, $staff): string {
            /** @var array{'complaint'|'withdrawal', ?string, ?string} $kind */
            /** @var array<int, int> $pieces */
            /** @var 'accepted'|'rejected'|'submitted' $status */
            $sequence = \count($requests) + 1;
            $id = DemoUuid::v5($this->namespace, 'return-request:'.$draft->index.':'.$sequence);
            $requested = [];
            foreach ($lines as $position => $line) {
                if (($pieces[$position] ?? 0) > 0) {
                    $requested[] = ['variantId' => $line->variantId, 'quantity' => $pieces[$position]];
                }
            }
            $requests[] = new ReturnRequestSpec(
                $id, $kind[0], $kind[1], $kind[2], $requested, new \DateTimeImmutable('@'.$submitted), DemoUuid::v5($this->namespace, 'return-request-key:'.$draft->index.':'.$sequence), $status,
                null === $decided ? null : new \DateTimeImmutable('@'.$decided), null === $decided ? null : $staff->id, null === $decided ? null : $staff->username, $rejectionReason, $returnId,
            );

            return $id;
        };

        $delivered = $cycle['deliveredAt']?->getTimestamp();
        if (null !== $delivered && $draft->returnDraw < self::RETURN_SHARE) {
            // The returned order: one whole return, or a part first and maybe the rest later, each from its request
            // (submitted 1 hour to 5 days before the parcel came back; still open while the parcel is on its way).
            $all = array_map(static fn (OrderLineSpec $line): int => $line->quantity, $lines);
            $steps = [$all];
            if ($shape < self::PARTIAL_SHARE && array_sum($all) > 1) {
                $first = \count($lines) > 1 ? \array_slice($all, 0, intdiv(\count($lines) + 1, 2)) : [1];
                $steps = [$first];
                if ($second < self::SECOND_SHARE) {
                    $steps[] = array_map(static fn (int $quantity, int $position): int => $quantity - ($first[$position] ?? 0), $all, array_keys($all));
                }
            }
            $at = $delivered + $draft->delays['return'];
            // The requests are numbered in the order they come in, so the next one is never submitted before the previous.
            $previous = 0;
            foreach ($steps as $k => $pieces) {
                $at += 0 === $k ? 0 : $gap;
                $submitted = $previous = max($delivered + 3_600, $at - $leads[$k], $previous + 1);
                if ($submitted >= $this->anchor) {
                    break;
                }
                $kind = $this->kindOf($submitted - $delivered, $complaintDraws[$k], $reasonDraws[$k]);
                if ($at >= $this->anchor) {
                    $request($submitted, $kind, $pieces, 'submitted', null, null, null);
                    break;
                }
                $requestId = DemoUuid::v5($this->namespace, 'return-request:'.$draft->index.':'.(\count($requests) + 1));
                $returnId = $register($pieces, $at, $requestId, $k, 'complaint' === $kind[0]);
                $request($submitted, $kind, $pieces, 'accepted', $at, null, $returnId);
            }
        } elseif (null !== $delivered) {
            // A request of one piece in the window of self-service of the anchor: open until its decision, rejected, or
            // accepted with its return.
            $open = $this->anchor - $delivered;
            if ($share < self::REQUEST_SHARE && $open > 3_600 && $open <= self::COMPLAINT_SECONDS) {
                $complaint = $complaintDraws[0] < self::COMPLAINT_SHARE || $open > self::WITHDRAWAL_SECONDS;
                $submitted = $delivered + 3_600 + (int) floor($offset * (min($open, $complaint ? self::COMPLAINT_SECONDS : self::WITHDRAWAL_SECONDS) - 3_600));
                $kind = $this->kindOf($complaint ? self::COMPLAINT_SECONDS : 0, $complaintDraws[0], $reasonDraws[0]);
                $pieces = [min(\count($lines) - 1, (int) floor($lineDraw * \count($lines))) => 1];
                $decided = $submitted + $decideDelay;
                if ($decided >= $this->anchor) {
                    $request($submitted, $kind, $pieces, 'submitted', null, null, null);
                } elseif ($decision < self::REJECT_SHARE) {
                    $request($submitted, $kind, $pieces, 'rejected', $decided, $rejection, null);
                } else {
                    $requestId = DemoUuid::v5($this->namespace, 'return-request:'.$draft->index.':1');
                    $returnId = $register($pieces, $decided, $requestId, 0, 'complaint' === $kind[0]);
                    $request($submitted, $kind, $pieces, 'accepted', $decided, null, $returnId);
                }
            }
        }

        // The payments Payment marks for a refund: one executed after the deadline of an order cancelled for it, and a
        // second payment of a paid order with the other method; marked at the execution, refunded by staff after it.
        $payments = [];
        $marked = function (string $what, string $provider, int $created, int $executed, string $reason) use (&$payments, $draft, $gross, $settler, $markDelay): void {
            if ($executed >= $this->anchor) {
                return;
            }
            $completed = $executed + $markDelay < $this->anchor ? new \DateTimeImmutable('@'.($executed + $markDelay)) : null;
            $payments[] = new PaymentSpec(
                DemoUuid::v5($this->namespace, 'payment:'.$what.':'.$draft->index), $provider, $gross, Uuid::v4()->toRfc4122(),
                hash('sha256', json_encode([$draft->id, $provider], \JSON_THROW_ON_ERROR)),
                new \DateTimeImmutable('@'.$created), new \DateTimeImmutable('@'.$executed), $reason,
                $completed, null === $completed ? null : $settler->id, null === $completed ? null : $settler->username,
            );
        };
        $placed = $draft->placedAt->getTimestamp();
        if ('payment_timeout' === $cycle['cancellationReason'] && null !== $cycle['cancelledAt'] && $late < self::LATE_PAYMENT_SHARE) {
            $marked('late', $draft->provider, $placed + 300, $cycle['cancelledAt']->getTimestamp() + $lateDelay, 'paid_after_deadline');
        }
        if (null !== $cycle['paidAt'] && $duplicate < self::DUPLICATE_SHARE) {
            $paid = $cycle['paidAt']->getTimestamp();
            $marked('duplicate', self::PROVIDERS[0] === $draft->provider ? self::PROVIDERS[1] : self::PROVIDERS[0], $paid - 30, $paid + $duplicateDelay, 'duplicate');
        }

        return ['cycle' => $cycle, 'returns' => $returns, 'requests' => $requests, 'payments' => $payments, 'versions' => $versions];
    }

    /**
     * The value of the first pieces of a line after its discount, as Order::refundOf() computes it (half up).
     */
    private static function refundOf(OrderLineSpec $line, int $pieces): int
    {
        return intdiv(2 * $line->lineGross * $pieces + $line->quantity, 2 * $line->quantity);
    }

    /**
     * A withdrawal while it is in its window of self-service (an optional reason), else a complaint with its reason and
     * description.
     *
     * @return array{'withdrawal'|'complaint', ?string, ?string}
     */
    private function kindOf(int $sinceDelivery, float $complaintDraw, float $reasonDraw): array
    {
        if ($sinceDelivery <= self::WITHDRAWAL_SECONDS && $complaintDraw >= self::COMPLAINT_SHARE) {
            return ['withdrawal', self::WITHDRAWAL_REASONS[(int) floor($reasonDraw * \count(self::WITHDRAWAL_REASONS))], null];
        }
        [$reason, $description] = self::COMPLAINTS[(int) floor($reasonDraw * \count(self::COMPLAINTS))];

        return ['complaint', $reason, $description];
    }

    /**
     * The copy of the catalog promotion that gave the unit price of a line: a percent or an amount off.
     */
    private static function copyOf(PromotionSpec $promotion, int $regularUnitGross): PromotionCopy
    {
        $amount = $promotion->benefit->amountOff();

        return null === $amount
            ? PromotionCopy::of($promotion->id, $promotion->name, $promotion->benefit->value() ?? 0, $regularUnitGross)
            : PromotionCopy::amount($promotion->id, $promotion->name, $amount, $regularUnitGross);
    }

    /**
     * The historical code of the order, if it draws one and one applies: valid at the placement, its minimum reached
     * (DiscountCode::rejectionFor of Pricing: the explicit minimum and the one of a percent) and, for a code with a
     * limit, the share of the limit of this part not used up. Both sides must allow the combination (decision R5): a
     * basket with a promotion that does not combine with the code, or with a code that does not combine with a catalog
     * promotion, has no code, because the application would price it without the code or with it on the other lines only
     * (R10). The generated orders take no cart promotion.
     *
     * @param list<UnitPrice>    $prices the prices of the lines
     * @param array<string, int> $uses
     */
    private function codeFor(OrderDraft $draft, int $subtotal, array $prices, array &$uses): ?DiscountCodeSpec
    {
        if ($draft->codeDraw >= $this->codeChance) {
            return null;
        }
        foreach ($this->codes as $code) {
            if (!$code->period->isValidAt($draft->placedAt)) {
                continue;
            }
            foreach ($prices as $price) {
                if (null !== $price->promotion && !($price->promotion->combinations->code && $code->combinations->catalog)) {
                    return null;
                }
            }
            $minimum = max($code->value->implicitMinimumGross() ?? 0, $code->minimumOrder?->gross() ?? 0);
            $limit = $this->partLimits[$code->id] ?? null;
            if ($subtotal < $minimum || (null !== $limit && ($uses[$code->id] ?? 0) >= $limit)) {
                return null;
            }
            $discount = BasketQuote::discountOf($code->value, $subtotal);
            if ($discount < 1 || $discount >= $subtotal) {
                return null;
            }
            if (null !== $limit) {
                $uses[$code->id] = ($uses[$code->id] ?? 0) + 1;
            }

            return $code;
        }

        return null;
    }

    /**
     * @return array{'customer'|'guest', GeneratedAccount|null, Person}
     */
    private function owner(OrderDraft $draft): array
    {
        if (null === $draft->customer) {
            return ['guest', null, $this->accounts->person('guest', OrderNumber::FIRST + $draft->index)];
        }
        $account = $this->accounts->customer($draft->customer);

        return ['customer', $account, $account->person];
    }

    /**
     * The cycle of the order up to the anchor: the moments of its steps, the status and the history.
     *
     * @return array{status: string, paidAt: ?\DateTimeImmutable, cancelledAt: ?\DateTimeImmutable, cancellationReason: ?string, shippedAt: ?\DateTimeImmutable, deliveredAt: ?\DateTimeImmutable, returnedAt: ?\DateTimeImmutable, refundAmount: ?int, refundDueAt: ?\DateTimeImmutable, refundCompletedAt: ?\DateTimeImmutable, refundCompletedBy: ?GeneratedAccount, history: list<StatusChangeSpec>}
     */
    private function cycle(OrderDraft $draft, int $gross): array
    {
        $placed = $draft->placedAt->getTimestamp();
        $cycle = ['status' => 'new', 'paidAt' => null, 'cancelledAt' => null, 'cancellationReason' => null, 'shippedAt' => null, 'deliveredAt' => null, 'returnedAt' => null, 'refundAmount' => null, 'refundDueAt' => null, 'refundCompletedAt' => null, 'refundCompletedBy' => null, 'history' => []];
        $history = [new StatusChangeSpec(0, null, 'new', $draft->placedAt, 'customer', null, null)];
        $step = function (string $to, int $at, ?int $staff) use (&$history, &$cycle): \DateTimeImmutable {
            $moment = new \DateTimeImmutable('@'.$at);
            $account = null === $staff ? null : $this->accounts->staff($staff);
            $history[] = new StatusChangeSpec(\count($history), $cycle['status'], $to, $moment, null === $account ? 'system' : 'staff', $account?->id, $account?->username);
            $cycle['status'] = $to;

            return $moment;
        };
        $refund = function (int $from) use (&$cycle, $gross, $draft): void {
            $due = $from + self::REFUND_SECONDS;
            $cycle['refundAmount'] = $gross;
            $cycle['refundDueAt'] = new \DateTimeImmutable('@'.$due);
            if ($from + $draft->delays['settle'] < $this->anchor) {
                $cycle['refundCompletedAt'] = new \DateTimeImmutable('@'.($from + $draft->delays['settle']));
                $cycle['refundCompletedBy'] = $this->accounts->staff($draft->staff['settle']);
            }
        };

        if ($draft->outcome < self::TIMEOUT_SHARE) {
            $cycle['cancelledAt'] = $step('cancelled', $placed + self::EXPIRY_SECONDS, null);
            $cycle['cancellationReason'] = 'payment_timeout';
        } else {
            $paid = $placed + $draft->delays['pay'];
            $cycle['paidAt'] = $step('paid', $paid, null);
            if ($draft->outcome < self::TIMEOUT_SHARE + self::STAFF_CANCEL_SHARE) {
                $cancelled = $paid + $draft->delays['cancel'];
                if ($cancelled < $this->anchor) {
                    $cycle['cancelledAt'] = $step('cancelled', $cancelled, $draft->staff['cancel']);
                    $cycle['cancellationReason'] = 'staff';
                    $refund($cancelled);
                }
            } else {
                $shipped = $paid + $draft->delays['ship'];
                $delivered = $shipped + $draft->delays['deliver'];
                if ($shipped < $this->anchor) {
                    $cycle['shippedAt'] = $step('shipped', $shipped, $draft->staff['ship']);
                }
                if ($delivered < $this->anchor) {
                    $cycle['deliveredAt'] = $step('delivered', $delivered, $draft->staff['deliver']);
                }
            }
        }
        $cycle['history'] = $history;

        return $cycle;
    }

    /**
     * The indexes of the orders placed while the code is valid: [first, last).
     *
     * @return array{int, int}
     */
    private function indexesOf(DiscountCodeSpec $code): array
    {
        $end = $code->period->endsAt();

        return [$this->traffic->indexAt($code->period->startsAt()), null === $end ? $this->orders : $this->traffic->indexAt($end)];
    }

    /**
     * A member of the list of the actors of an operation, drawn with one fixed draw, so the staff plan (the length of the
     * list) moves no other draw of the order.
     *
     * @param non-empty-list<int> $actors
     */
    private static function actor(Prng $prng, array $actors): int
    {
        return $actors[min(\count($actors) - 1, (int) ($prng->float() * \count($actors)))];
    }
}
