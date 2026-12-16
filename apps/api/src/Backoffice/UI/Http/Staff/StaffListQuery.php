<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Shared\Domain\Text;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The phrase and the page of a list of staff accounts (GET /api/v1/admin/roles/{id}/members, and the base of
 * StaffAccountListQuery). Every parameter is taken as it comes (`mixed`) and checked here, so a value
 * of the wrong kind (`q[]=…`, `page=x`) gets the same Polish message as a bad value; the messages never contain the
 * submitted value.
 */
final readonly class StaffListQuery
{
    public const int MAX_TERM_LENGTH = 100;
    public const int MAX_PAGE = 1000;
    public const int MAX_PER_PAGE = 100;
    public const int DEFAULT_PER_PAGE = 25;
    public const string BAD_TERM = 'Szukana fraza to fragment loginu, imienia, nazwiska albo e-maila, od 1 do 100 znaków bez znaków sterujących.';
    public const string BAD_PAGE = 'Numer strony to liczba całkowita od 1 do 1000.';
    public const string BAD_PER_PAGE = 'Liczba wyników na stronie to liczba całkowita od 1 do 100.';

    public function __construct(
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: self::MAX_TERM_LENGTH)]
        public mixed $q = null,
        #[OA\Property(type: 'integer', minimum: 1, maximum: self::MAX_PAGE)]
        public mixed $page = null,
        #[OA\Property(type: 'integer', minimum: 1, maximum: self::MAX_PER_PAGE)]
        public mixed $perPage = null,
    ) {
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if (null !== $this->q && null === $this->term()) {
            $context->buildViolation(self::BAD_TERM)->atPath('q')->addViolation();
        }
        if (null !== $this->page && null === $this->pageNumber()) {
            $context->buildViolation(self::BAD_PAGE)->atPath('page')->addViolation();
        }
        if (null !== $this->perPage && null === $this->pageSize()) {
            $context->buildViolation(self::BAD_PER_PAGE)->atPath('perPage')->addViolation();
        }
    }

    /**
     * The phrase once validated, trimmed by the rule of texts: null without the parameter and for a phrase that is none.
     */
    public function term(): ?string
    {
        if (!\is_string($this->q) || Text::hasForbiddenCharacters($this->q)) {
            return null;
        }
        $term = Text::normalize($this->q);

        return '' !== $term && Text::length($term) <= self::MAX_TERM_LENGTH ? $term : null;
    }

    public function pageNumber(): ?int
    {
        return null === $this->page ? 1 : self::number($this->page, self::MAX_PAGE);
    }

    public function pageSize(): ?int
    {
        return null === $this->perPage ? self::DEFAULT_PER_PAGE : self::number($this->perPage, self::MAX_PER_PAGE);
    }

    private static function number(mixed $value, int $max): ?int
    {
        $number = \is_int($value) ? $value : (\is_string($value) && 1 === preg_match('/^[0-9]{1,4}$/D', $value) ? (int) $value : null);

        return null !== $number && $number >= 1 && $number <= $max ? $number : null;
    }
}
