<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/variants/{variantId}/stock/corrections. All keys are required. The values are taken as
 * JSON gives them and validated, never cast. The messages a staff member sees at a field are in Polish. The actor is
 * never part of the body, it comes from the token.
 */
final readonly class CorrectStockRequest
{
    private const string REASON_MESSAGE = 'Wybierz powód korekty: inwentaryzacja, uszkodzenie, zaginięcie albo inne.';

    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz magazyn.'),
            new Assert\Type('string', message: 'Wybierz magazyn.'),
            new Assert\Regex(pattern: '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', message: 'Wybierz magazyn.'),
        ])]
        public mixed $warehouseId,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Stan policzony jest wymagany.'),
            new Assert\Type('integer', message: 'Stan policzony musi być liczbą całkowitą.'),
            new Assert\Range(notInRangeMessage: 'Stan policzony musi wynosić od 0 do 1 000 000 szt.', min: 0, max: StockItem::MAX_PHYSICAL),
        ])]
        public mixed $physical,
        #[Assert\Type('integer', message: 'Wersja stanu musi być liczbą całkowitą albo null.')]
        public mixed $version,
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::REASON_MESSAGE),
            new Assert\Type('string', message: self::REASON_MESSAGE),
            new Assert\Choice(choices: ['inventory_count', 'damage', 'loss', 'other'], message: self::REASON_MESSAGE),
        ])]
        public mixed $reason,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: StockNoteRules::BAD_CHARACTERS, allowed: StockNote::ALLOWED),
            new Assert\Length(max: StockNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
    ) {
    }

    /**
     * Another reason is explained in the note; the domain refuses it too, this puts the message at the field. A text
     * without a visible character (the rule of texts) is no note; one with a forbidden character has its own violation.
     */
    #[Assert\Callback]
    public function validateNoteOfAnotherReason(ExecutionContextInterface $context): void
    {
        if ('other' === $this->reason && (null === $this->note || StockNoteRules::isBlank($this->note))) {
            $context->buildViolation('Przy powodzie „inne” notatka jest wymagana.')->atPath('note')->addViolation();
        }
    }
}
