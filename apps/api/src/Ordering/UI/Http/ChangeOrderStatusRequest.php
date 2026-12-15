<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Application\Port\PickedQuantity;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderLine;
use App\Ordering\Domain\StaffNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/orders/{orderId}/status-changes. All keys are required. The values are taken as JSON
 * gives them and validated, never cast; the rules of the note are the ones of StaffNote, with its messages, so a
 * staff member sees them at the field. The tracking number is taken by a shipment only (W8 of
 * docs/features/delivery/spec.md) and the picking plan too (R6 of docs/features/warehouses/spec.md), the returned pieces
 * (`lines`, the shape of ReturnLinesInput) by a return only (F8 of docs/features/invoicing/spec.md), null for the whole
 * order; all three keys are required for every transition. The staff member is never part of the body, it comes from
 * the token.
 */
#[OA\Schema(description: 'A change of the status of an order, based on the version of the order the staff member saw.', required: ['transition', 'version', 'note', 'trackingNumber', 'picking', 'lines'])]
final readonly class ChangeOrderStatusRequest
{
    /** The values of StaffTransition. */
    public const array TRANSITIONS = ['ship', 'deliver', 'cancel', 'return'];
    /** The transitions that need a note (P7). */
    private const array NOTE_REQUIRED = ['cancel', 'return'];
    /** At most one element per unit of a full order: every unit of every line from another warehouse. */
    public const int MAX_PICKING = Order::MAX_LINES * OrderLine::MAX_QUANTITY;
    private const string PICKING = 'Plan kompletacji musi być niepustą listą najwyżej '.self::MAX_PICKING.' pozycji.';
    private const string PICKING_ONLY_WITH_SHIPMENT = 'Plan kompletacji podaje się tylko przy wysyłce.';
    private const string PICKED = 'Pozycja planu musi być obiektem z wariantem, magazynem i liczbą sztuk.';
    private const string VARIANT_ID = 'Identyfikator wariantu musi być UUID.';
    private const string WAREHOUSE_ID = 'Identyfikator magazynu musi być UUID.';
    private const string QUANTITY = 'Liczba sztuk musi być liczbą całkowitą od 1 do 99.';
    private const string REPEATED = 'Wariant i magazyn mogą wystąpić w planie tylko raz.';

    public function __construct(
        #[OA\Property(type: 'string', description: '`ship` (paid → shipped), `deliver` (shipped → delivered), `cancel` (paid → cancelled, a refund to do), `return` (shipped or delivered → returned, a refund to do).', enum: self::TRANSITIONS, example: 'ship')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz zmianę statusu.'),
            new Assert\Type('string', message: 'Wybierz zmianę statusu: wysłane, dostarczone, anulowanie albo zwrot.'),
            new Assert\Choice(choices: self::TRANSITIONS, message: 'Wybierz zmianę statusu: wysłane, dostarczone, anulowanie albo zwrot.'),
        ])]
        public mixed $transition,
        #[OA\Property(type: 'integer', description: 'The `version` of the order the change is based on.', minimum: 1, example: 2)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
        #[OA\Property(type: 'string', description: 'One line, at most 500 characters once trimmed of white space and invisible characters at the ends, without control characters or line separators; required for `cancel` and `return`, otherwise null or a text without a visible character for none.', maxLength: StaffNote::MAX_LENGTH, nullable: true, example: 'Kurier DPD')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: 'Notatka zawiera niedozwolone znaki.'),
            new Assert\Length(max: StaffNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', charsetMessage: 'Notatka zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
        #[OA\Property(type: 'string', description: 'The tracking number of the shipment, for `ship` only: 1 to 40 ASCII letters, digits and hyphens once trimmed of white space. Null or nothing but white space is no number, for every transition; any other value of another transition is refused.', maxLength: 40, nullable: true, example: 'JJD0002-4455')]
        public mixed $trackingNumber,
        #[OA\Property(
            description: 'The picking plan of the shipment, for `ship` only (null for the other transitions): the units of every line of the order by warehouse, as the picking plan of the order gave them (`GET /api/v1/admin/reservations/{reservationKey}/picking-plan`). Each variant and warehouse at most once. A plan that no longer fits the stock (another variant or number of units than the lines, or more than a warehouse holds) is a 409 `picking-plan-changed` and nothing is changed.',
            type: 'array',
            nullable: true,
            minItems: 1,
            maxItems: self::MAX_PICKING,
            items: new OA\Items(
                required: ['variantId', 'warehouseId', 'quantity'],
                properties: [
                    new OA\Property(property: 'variantId', type: 'string', format: 'uuid', description: 'A variant of a line of the order (any letter case).'),
                    new OA\Property(property: 'warehouseId', type: 'string', format: 'uuid', description: 'The warehouse the units leave (any letter case).'),
                    new OA\Property(property: 'quantity', type: 'integer', minimum: 1, maximum: OrderLine::MAX_QUANTITY, description: 'Units of the variant taken from the warehouse.'),
                ],
                type: 'object',
            ),
        )]
        public mixed $picking,
        #[OA\Property(
            description: 'The returned pieces, for `return` only: each variant of the order at most once, 0 up to the quantity of its line, at least one piece in all; a line left out is 0. Null returns the whole order, and is the only value of the other transitions. At most 50 elements.',
            type: 'array',
            maxItems: Order::MAX_LINES,
            nullable: true,
            items: new OA\Items(
                required: ['variantId', 'quantity'],
                properties: [
                    new OA\Property(property: 'variantId', type: 'string', format: 'uuid', description: 'A variant of a line of the order (any letter case).'),
                    new OA\Property(property: 'quantity', type: 'integer', minimum: 0, maximum: OrderLine::MAX_QUANTITY, description: 'Returned pieces, at most the quantity of the line.'),
                ],
                type: 'object',
            ),
        )]
        public mixed $lines,
    ) {
    }

    /**
     * Only a return takes lines, and then of the shape of ReturnLinesInput; any value of another transition gets the
     * message of the transition first.
     */
    #[Assert\Callback]
    public function validateLines(ExecutionContextInterface $context): void
    {
        if (null === $this->lines || !\in_array($this->transition, self::TRANSITIONS, true)) {
            return;
        }
        $violation = 'return' === $this->transition ? ReturnLinesInput::violation($this->lines) : ['lines', 'Pozycje zwrotu można podać tylko przy zwrocie.'];
        if (null !== $violation) {
            $context->buildViolation($violation[1])->atPath($violation[0])->addViolation();
        }
    }

    /**
     * A shipment needs a non-empty list of picked units, each variant and warehouse once; another transition takes
     * null. At most one violation, at the first wrong place: the list, an element or its field. Whether the plan fits
     * the order and the stock is for Inventory (409).
     */
    #[Assert\Callback]
    public function validatePicking(ExecutionContextInterface $context): void
    {
        if (!\in_array($this->transition, self::TRANSITIONS, true)) {
            return;
        }
        if ('ship' !== $this->transition) {
            if (null !== $this->picking) {
                $context->buildViolation(self::PICKING_ONLY_WITH_SHIPMENT)->atPath('picking')->addViolation();
            }

            return;
        }
        $picking = $this->picking;
        if (!\is_array($picking) || [] === $picking || !array_is_list($picking) || \count($picking) > self::MAX_PICKING) {
            $context->buildViolation(self::PICKING)->atPath('picking')->addViolation();

            return;
        }
        $seen = [];
        foreach ($picking as $index => $units) {
            $violation = self::violationOf($units);
            if (null === $violation) {
                \assert(\is_array($units) && \is_string($units['variantId']) && \is_string($units['warehouseId']));
                $pair = strtolower($units['variantId']).' '.strtolower($units['warehouseId']);
                $violation = isset($seen[$pair]) ? ['', self::REPEATED] : null;
                $seen[$pair] = true;
            }
            if (null !== $violation) {
                $context->buildViolation($violation[1])->atPath('picking['.$index.']'.$violation[0])->addViolation();

                return;
            }
        }
    }

    /**
     * @return list<ReturnLine>|null the returned pieces once validated, null for the whole order
     */
    public function lines(): ?array
    {
        return null === $this->lines ? null : ReturnLinesInput::lines($this->lines);
    }

    /**
     * @return list<PickedQuantity> the plan once validated; empty for a transition other than a shipment
     */
    public function picking(): array
    {
        if (null === $this->picking) {
            return [];
        }
        \assert(\is_array($this->picking) && array_is_list($this->picking));

        return array_map(static function (mixed $units): PickedQuantity {
            \assert(\is_array($units) && \is_string($units['variantId'] ?? null) && \is_string($units['warehouseId'] ?? null) && \is_int($units['quantity'] ?? null));

            return new PickedQuantity($units['variantId'], $units['warehouseId'], $units['quantity']);
        }, $this->picking);
    }

    /**
     * @return array{string, string}|null the path inside the element (`''` for the element) and the message, null for none
     */
    private static function violationOf(mixed $units): ?array
    {
        if (!\is_array($units) || ([] !== $units && array_is_list($units))) {
            return ['', self::PICKED];
        }
        foreach (['variantId' => self::VARIANT_ID, 'warehouseId' => self::WAREHOUSE_ID] as $key => $message) {
            $id = $units[$key] ?? null;
            if (!\is_string($id) || 1 !== preg_match('/^'.BackofficeOrderController::UUID.'$/D', $id)) {
                return ['.'.$key, $message];
            }
        }
        $quantity = $units['quantity'] ?? null;
        if (!\is_int($quantity) || $quantity < 1 || $quantity > OrderLine::MAX_QUANTITY) {
            return ['.quantity', self::QUANTITY];
        }

        return null;
    }

    /**
     * Only a shipment takes a number, and then of the shape of TrackingNumber; any other value of another transition,
     * of any type or format, gets the message of the transition first. An unknown transition has its own violation.
     */
    #[Assert\Callback]
    public function validateTrackingNumber(ExecutionContextInterface $context): void
    {
        if (!\in_array($this->transition, self::TRANSITIONS, true)) {
            return;
        }
        $violation = 'ship' === $this->transition
            ? TrackingNumberInput::violation($this->trackingNumber)
            : (TrackingNumberInput::isNone($this->trackingNumber) ? null : TrackingNumberInput::ONLY_WITH_SHIPMENT);
        if (null !== $violation) {
            $context->buildViolation($violation)->atPath('trackingNumber')->addViolation();
        }
    }

    /**
     * A cancellation and a return are explained in the note; the domain refuses them without one too, this puts the
     * message at the field before the permission and the order are checked. A note without a visible character (the rule of
     * texts) is no note; one with a forbidden character already has its violation.
     */
    #[Assert\Callback]
    public function validateRequiredNote(ExecutionContextInterface $context): void
    {
        if (\in_array($this->transition, self::NOTE_REQUIRED, true) && (null === $this->note || (\is_string($this->note) && !Text::hasForbiddenCharacters($this->note) && '' === Text::normalize($this->note)))) {
            $context->buildViolation('Notatka jest wymagana.')->atPath('note')->addViolation();
        }
    }
}
