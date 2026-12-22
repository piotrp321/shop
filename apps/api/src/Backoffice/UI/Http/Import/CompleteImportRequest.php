<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/imports/{id}/complete.
 */
final readonly class CompleteImportRequest
{
    private const string PARTS = 'Lista części musi mieć od 1 do 10000 części.';
    private const string ETAG = 'ETag części musi być tekstem od 1 do 200 znaków.';

    public function __construct(
        #[Assert\NotNull(message: 'Lista części jest wymagana.')]
        public mixed $parts,
    ) {
    }

    #[Assert\Callback]
    public function validateParts(ExecutionContextInterface $context): void
    {
        if (null === $this->parts) {
            return;
        }
        $violation = ImportParts::violation($this->parts, ImportParts::MAX_NUMBER, 'etag', self::isEtag(...), self::ETAG, self::PARTS);
        if (null !== $violation) {
            $context->buildViolation($violation[1])->atPath($violation[0])->addViolation();
        }
    }

    /**
     * @return array<int, string> number => ETag
     */
    public function parts(): array
    {
        \assert(\is_array($this->parts) && array_is_list($this->parts));

        /** @var list<array<string, mixed>> $parts */
        $parts = $this->parts;

        return ImportParts::byNumber($parts, 'etag');
    }

    private static function isEtag(mixed $value): bool
    {
        return \is_string($value) && '' !== $value && \strlen($value) <= 200 && 1 !== preg_match('/[\x00-\x1F\x7F]/', $value);
    }
}
