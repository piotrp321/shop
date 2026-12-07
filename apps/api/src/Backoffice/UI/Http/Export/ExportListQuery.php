<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The query string of GET /api/v1/admin/exports, with the rules of the panel's lists.
 */
final readonly class ExportListQuery
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;
    /** Longer than any cursor the API hands out. */
    public const int MAX_CURSOR_LENGTH = 2048;
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';
    public const string MINE = 'mine';
    public const string ALL = 'all';
    public const string BAD_AUTHOR = 'Autor może mieć tylko wartość mine albo all.';

    public function __construct(
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH)]
        public ?string $after = null,
        #[Assert\Range(min: 1, max: self::MAX_PER_PAGE)]
        public int $perPage = self::DEFAULT_PER_PAGE,
        // A string checked by validateAuthor; `all` when not given.
        #[OA\Property(type: 'string', enum: [self::MINE, self::ALL], default: self::ALL)]
        public mixed $author = self::ALL,
    ) {
    }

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
}
