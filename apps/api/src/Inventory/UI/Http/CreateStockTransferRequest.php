<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Transfer\StockTransfer;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/stock-transfers. All keys are required. The values are taken as JSON gives them and
 * validated, never cast; the messages are shown to a staff member at the field, so they are in Polish. The actor is
 * never part of the body, it comes from the token.
 */
#[OA\Schema(description: 'A transfer of units of variants from one warehouse to another.', required: ['sourceWarehouseId', 'destinationWarehouseId', 'note', 'lines'])]
final readonly class CreateStockTransferRequest
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';
    private const string LINES = 'Dodaj od 1 do 1000 pozycji.';
    private const string LINE = 'Pozycja musi być obiektem z wariantem i ilością.';
    private const string VARIANT_ID = 'Wybierz wariant.';
    private const string QUANTITY = 'Ilość musi być liczbą całkowitą od 1 do 1 000 000 szt.';
    private const string REPEATED = 'Wariant może wystąpić w przesunięciu tylko raz.';

    public function __construct(
        #[OA\Property(type: 'string', description: 'The warehouse the units leave (UUID).', format: 'uuid')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz magazyn źródłowy.'),
            new Assert\Type('string', message: 'Wybierz magazyn źródłowy.'),
            new Assert\Regex(pattern: self::UUID, message: 'Wybierz magazyn źródłowy.'),
        ])]
        public mixed $sourceWarehouseId,
        #[OA\Property(type: 'string', description: 'The warehouse the units come into (UUID), another than the source.', format: 'uuid')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz magazyn docelowy.'),
            new Assert\Type('string', message: 'Wybierz magazyn docelowy.'),
            new Assert\Regex(pattern: self::UUID, message: 'Wybierz magazyn docelowy.'),
        ])]
        public mixed $destinationWarehouseId,
        #[OA\Property(type: 'string', description: 'A note, at most 500 characters once trimmed; null or a text without a visible character for none.', maxLength: StockNote::MAX_LENGTH, nullable: true)]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: StockNoteRules::BAD_CHARACTERS, allowed: StockNote::ALLOWED),
            new Assert\Length(max: StockNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
        #[OA\Property(
            description: 'The variants and their units, each variant once.',
            type: 'array',
            minItems: 1,
            maxItems: StockTransfer::MAX_LINES,
            items: new OA\Items(
                required: ['variantId', 'quantity'],
                properties: [
                    new OA\Property(property: 'variantId', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'quantity', type: 'integer', minimum: 1, maximum: StockTransfer::MAX_QUANTITY),
                ],
                type: 'object',
            ),
        )]
        public mixed $lines,
    ) {
    }

    #[Assert\Callback]
    public function validateWarehouses(ExecutionContextInterface $context): void
    {
        if (\is_string($this->sourceWarehouseId) && \is_string($this->destinationWarehouseId) && 0 === strcasecmp($this->sourceWarehouseId, $this->destinationWarehouseId)) {
            $context->buildViolation('Magazyn docelowy musi być inny niż źródłowy.')->atPath('destinationWarehouseId')->addViolation();
        }
    }

    /**
     * At most one violation, at the first wrong place: the list, an element or its field.
     */
    #[Assert\Callback]
    public function validateLines(ExecutionContextInterface $context): void
    {
        $lines = $this->lines;
        if (!\is_array($lines) || [] === $lines || !array_is_list($lines) || \count($lines) > StockTransfer::MAX_LINES) {
            $context->buildViolation(self::LINES)->atPath('lines')->addViolation();

            return;
        }
        $seen = [];
        foreach ($lines as $index => $line) {
            $violation = self::violationOf($line);
            if (null === $violation) {
                \assert(\is_array($line) && \is_string($line['variantId']));
                $id = strtolower($line['variantId']);
                $violation = isset($seen[$id]) ? ['.variantId', self::REPEATED] : null;
                $seen[$id] = true;
            }
            if (null !== $violation) {
                $context->buildViolation($violation[1])->atPath('lines['.$index.']'.$violation[0])->addViolation();

                return;
            }
        }
    }

    /**
     * @return list<array{variantId: string, quantity: int}> the lines once validated
     */
    public function lines(): array
    {
        \assert(\is_array($this->lines) && array_is_list($this->lines));

        return array_map(static function (mixed $line): array {
            \assert(\is_array($line) && \is_string($line['variantId'] ?? null) && \is_int($line['quantity'] ?? null));

            return ['variantId' => $line['variantId'], 'quantity' => $line['quantity']];
        }, $this->lines);
    }

    /**
     * @return array{string, string}|null the path inside the element and the message, null for none
     */
    private static function violationOf(mixed $line): ?array
    {
        if (!\is_array($line) || ([] !== $line && array_is_list($line))) {
            return ['', self::LINE];
        }
        $id = $line['variantId'] ?? null;
        if (!\is_string($id) || 1 !== preg_match(self::UUID, $id)) {
            return ['.variantId', self::VARIANT_ID];
        }
        $quantity = $line['quantity'] ?? null;
        if (!\is_int($quantity) || $quantity < 1 || $quantity > StockTransfer::MAX_QUANTITY) {
            return ['.quantity', self::QUANTITY];
        }

        return null;
    }
}
