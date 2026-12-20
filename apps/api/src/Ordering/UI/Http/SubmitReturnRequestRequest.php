<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestReason;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/me/orders/{orderId}/return-requests and /api/v1/orders/{orderId}/return-requests. The values are
 * taken as JSON gives them and validated, never cast; the rules of ReturnRequest::submit() with its messages, each at
 * its field. Which variants belong to the order and how many pieces are still free is the rule of the order (422 at
 * `lines[i]`).
 */
final class SubmitReturnRequestRequest
{
    private const string KIND = 'Wybierz zwrot albo reklamację.';
    private const string REASON = 'Wybierz powód z listy.';
    private const string DESCRIPTION_CHARACTERS = 'Opis zawiera niedozwolone znaki.';

    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::KIND),
            new Assert\Type('string', message: self::KIND),
            new Assert\Choice(callback: [self::class, 'kinds'], message: self::KIND),
        ])]
        public mixed $kind = null,
        #[Assert\Sequentially([
            new Assert\Type('string', message: self::REASON),
            new Assert\Choice(callback: [self::class, 'reasons'], message: self::REASON),
        ])]
        public mixed $reason = null,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Opis musi być tekstem.'),
            new TextCharacters(message: self::DESCRIPTION_CHARACTERS, allowed: ReturnRequest::DESCRIPTION_ALLOWED),
            new Assert\Length(max: ReturnRequest::DESCRIPTION_MAX_LENGTH, maxMessage: 'Opis może mieć najwyżej 2000 znaków.', charsetMessage: self::DESCRIPTION_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $description = null,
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
