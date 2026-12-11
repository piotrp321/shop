<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestReason;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/me/orders/{orderId}/return-requests and /api/v1/orders/{orderId}/return-requests. The values are
 * taken as JSON gives them and validated, never cast; the rules of ReturnRequest::submit() with its messages, each at
 * its field. Which variants belong to the order and how many pieces are still free is the rule of the order (422 at
 * `lines[i]`).
 */
#[OA\Schema(description: 'A return (withdrawal) or complaint request of pieces of a delivered order.', required: ['kind', 'lines'])]
final class SubmitReturnRequestRequest
{
    private const string KIND = 'Wybierz zwrot albo reklamację.';
    private const string REASON = 'Wybierz powód z listy.';
    private const string DESCRIPTION_CHARACTERS = 'Opis zawiera niedozwolone znaki.';

    public function __construct(
        #[OA\Property(type: 'string', enum: ['withdrawal', 'complaint'], description: '`withdrawal`: a return within 14 days of the delivery (the withdrawal from the contract); `complaint`: a defect, within 24 months.', example: 'withdrawal')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::KIND),
            new Assert\Type('string', message: self::KIND),
            new Assert\Choice(callback: [self::class, 'kinds'], message: self::KIND),
        ])]
        public mixed $kind = null,
        #[OA\Property(type: 'string', enum: ['changed_mind', 'wrong_size', 'not_as_expected', 'damaged', 'defective', 'not_as_described', 'wrong_item', 'other'], nullable: true, description: 'The reason, from the list of the kind: `changed_mind`, `wrong_size`, `not_as_expected` or `other` for a return (optional); `damaged`, `defective`, `not_as_described`, `wrong_item` or `other` for a complaint (required).', example: 'wrong_size')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: self::REASON),
            new Assert\Choice(callback: [self::class, 'reasons'], message: self::REASON),
        ])]
        public mixed $reason = null,
        #[OA\Property(type: 'string', nullable: true, maxLength: ReturnRequest::DESCRIPTION_MAX_LENGTH, description: 'What happened, in lines (only a line feed among the control characters), at most 2000 characters once trimmed; required, at least 10 characters, for a complaint.', example: 'Ekran nie włącza się po tygodniu używania.')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Opis musi być tekstem.'),
            new TextCharacters(message: self::DESCRIPTION_CHARACTERS, allowed: ReturnRequest::DESCRIPTION_ALLOWED),
            new Assert\Length(max: ReturnRequest::DESCRIPTION_MAX_LENGTH, maxMessage: 'Opis może mieć najwyżej 2000 znaków.', charsetMessage: self::DESCRIPTION_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $description = null,
        #[OA\Property(
            type: 'array',
            description: 'The requested pieces: each variant of the order at most once, 1 to the pieces still free to request (`requestableQuantity` of the line). At most 50 elements.',
            maxItems: 50,
            minItems: 1,
            items: new OA\Items(required: ['variantId', 'quantity'], properties: [
                new OA\Property(property: 'variantId', type: 'string', format: 'uuid'),
                new OA\Property(property: 'quantity', type: 'integer', minimum: 1, maximum: 99),
            ], type: 'object'),
        )]
        #[Assert\NotNull(message: 'Lista pozycji jest wymagana.')]
        public mixed $lines = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function kinds(): array
    {
        return array_map(static fn (ReturnRequestKind $kind): string => $kind->value, ReturnRequestKind::cases());
    }

    /**
     * @return list<string>
     */
    public static function reasons(): array
    {
        return array_map(static fn (ReturnRequestReason $reason): string => $reason->value, ReturnRequestReason::cases());
    }

    /**
     * The rules between the fields: the reason of the list of the kind (required for a complaint), the description of
     * a complaint, the shape of the lines.
     */
    #[Assert\Callback]
    public function validateRequest(ExecutionContextInterface $context): void
    {
        $violation = null === $this->lines ? null : ReturnLinesInput::violation($this->lines);
        if (null !== $violation) {
            $context->buildViolation($violation[1])->atPath($violation[0])->addViolation();
        }
        $kind = \is_string($this->kind) ? ReturnRequestKind::tryFrom($this->kind) : null;
        if (null === $kind) {
            return;
        }
        if (null === $this->reason && ReturnRequestKind::Complaint === $kind) {
            $context->buildViolation('Podaj powód reklamacji.')->atPath('reason')->addViolation();
        }
        $reason = \is_string($this->reason) ? ReturnRequestReason::tryFrom($this->reason) : null;
        if (null !== $reason && !$reason->belongsTo($kind)) {
            $context->buildViolation(self::REASON)->atPath('reason')->addViolation();
        }
        $description = null === $this->description ? '' : (\is_string($this->description) ? Text::normalize($this->description) : null);
        if (ReturnRequestKind::Complaint === $kind && null !== $description && Text::length($description) < ReturnRequest::COMPLAINT_DESCRIPTION_MIN_LENGTH) {
            $context->buildViolation('Opisz problem w co najmniej 10 znakach.')->atPath('description')->addViolation();
        }
    }

    /**
     * @return list<ReturnLine> the lines once validated
     */
    public function lines(): array
    {
        return ReturnLinesInput::lines($this->lines);
    }
}
