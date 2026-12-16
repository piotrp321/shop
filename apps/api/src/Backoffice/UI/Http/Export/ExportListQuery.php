<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The query string of GET /api/v1/admin/exports and /imports, with the rules of the panel's lists. The type and the
 * status are closed lists of the kind of the jobs, which the controller hands to types() and status().
 */
final class ExportListQuery
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;
    /** Longer than any cursor the API hands out. */
    public const int MAX_CURSOR_LENGTH = 2048;
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';
    public const string MINE = 'mine';
    public const string ALL = 'all';
    public const string BAD_AUTHOR = 'Autor może mieć tylko wartość mine albo all.';
    public const string BAD_TYPE = 'Nieznany typ.';
    public const string BAD_STATUS = 'Nieznany status.';

    public function __construct(
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH)]
        public readonly ?string $after = null,
        // A string checked by validateAuthor; `all` when not given.
        #[OA\Property(type: 'string', enum: [self::MINE, self::ALL], default: self::ALL)]
        public readonly mixed $author = self::ALL,
        // Strings checked against the closed lists of the kind of the jobs by types() and status().
        #[OA\Property(type: 'string')]
        public readonly mixed $type = null,
        #[OA\Property(type: 'string')]
        public readonly mixed $status = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: self::MAX_PER_PAGE)]
    public int $perPage = self::DEFAULT_PER_PAGE;

    #[Assert\Callback]
    public function validateAuthor(ExecutionContextInterface $context): void
    {
        if (!\in_array($this->author, [self::MINE, self::ALL], true)) {
            $context->buildViolation(self::BAD_AUTHOR)->atPath('author')->addViolation();
        }
    }

    public function onlyMine(): bool
    {
        return self::MINE === $this->author;
    }

    /**
     * The types to list: the requested one when the staff member may list it (else none), or all they may list.
     *
     * @param list<string> $known   every type of the kind
     * @param list<string> $allowed the types the staff member may list now
     *
     * @return list<string>
     *
     * @throws ValidationFailedException an unknown type
     */
    public function types(array $known, array $allowed): array
    {
        if (null === $this->type) {
            return $allowed;
        }
        if (!\in_array($this->type, $known, true)) {
            throw $this->invalid('type', self::BAD_TYPE, $this->type);
        }

        return \in_array($this->type, $allowed, true) ? [$this->type] : [];
    }

    /**
     * @param list<string> $statuses every status of the kind
     *
     * @throws ValidationFailedException an unknown status
     */
    public function status(array $statuses): ?string
    {
        if (null === $this->status) {
            return null;
        }
        if (!\is_string($this->status) || !\in_array($this->status, $statuses, true)) {
            throw $this->invalid('status', self::BAD_STATUS, $this->status);
        }

        return $this->status;
    }

    private function invalid(string $path, string $message, mixed $value): ValidationFailedException
    {
        return new ValidationFailedException($this, new ConstraintViolationList([new ConstraintViolation($message, null, [], $this, $path, $value)]));
    }
}
