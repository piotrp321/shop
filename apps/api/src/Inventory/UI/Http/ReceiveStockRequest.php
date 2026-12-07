<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/variants/{variantId}/stock/receipts. Both keys are required. The values are taken as JSON
 * gives them and validated, never cast: a number in a string or with a fraction (also `5.0`) is a violation. The
 * messages of the ranges are shown to a staff member at the field, so they are in Polish. The actor is never part of
 * the body, it comes from the token.
 */
#[OA\Schema(description: 'Delivered units of a product variant.', required: ['warehouseId', 'quantity', 'note'])]
final readonly class ReceiveStockRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'The warehouse the units come into (UUID).', format: 'uuid', example: '0193a000-0000-7000-8000-000000000001')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz magazyn.'),
            new Assert\Type('string', message: 'Wybierz magazyn.'),
            new Assert\Regex(pattern: '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', message: 'Wybierz magazyn.'),
        ])]
        public mixed $warehouseId,
        #[OA\Property(type: 'integer', description: 'Units received, from 1 to 100 000. The physical stock may not exceed 1 000 000.', minimum: 1, maximum: StockItem::MAX_RECEIPT, example: 24)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Ilość jest wymagana.'),
            new Assert\Type('integer', message: 'Ilość musi być liczbą całkowitą.'),
            new Assert\Range(notInRangeMessage: 'Ilość musi wynosić od 1 do 100 000 szt.', min: 1, max: StockItem::MAX_RECEIPT),
        ])]
        public mixed $quantity,
        #[OA\Property(type: 'string', description: 'A note, at most 500 characters once trimmed of white space and invisible characters at the ends, without control characters other than tab and line breaks; null or a text without a visible character for none.', maxLength: StockNote::MAX_LENGTH, nullable: true, example: 'Dostawa od Biegam sp. z o.o.')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: StockNoteRules::BAD_CHARACTERS, allowed: StockNote::ALLOWED),
            new Assert\Length(max: StockNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
    ) {
    }
}
