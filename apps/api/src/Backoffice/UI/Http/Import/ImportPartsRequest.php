<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/imports/{id}/parts.
 */
#[OA\Schema(description: 'The parts of the file to get addresses for.', required: ['parts'])]
final readonly class ImportPartsRequest
{
    public const int MAX_PARTS = 100;
    private const string PARTS = 'Lista części musi mieć od 1 do 100 części.';
    private const string SHA256 = 'Suma kontrolna musi być SHA-256 zapisanym w base64.';
    private const string BEYOND = 'Numer części musi wynosić od 1 do %d, bo tyle części ma plik.';

    public function __construct(
        #[OA\Property(
            type: 'array',
            minItems: 1,
            maxItems: self::MAX_PARTS,
            items: new OA\Items(type: 'object', required: ['number', 'sha256'], properties: [
                new OA\Property(property: 'number', type: 'integer', minimum: 1, maximum: ImportParts::MAX_NUMBER, description: 'The number of the part, from 1.'),
                new OA\Property(property: 'sha256', type: 'string', minLength: 44, maxLength: 44, description: 'SHA-256 of the content of the part, in base64.'),
            ]),
        )]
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
        $violation = ImportParts::violation($this->parts, self::MAX_PARTS, 'sha256', self::isSha256(...), self::SHA256, self::PARTS);
        if (null !== $violation) {
            $context->buildViolation($violation[1])->atPath($violation[0])->addViolation();
        }
    }

    /**
     * The first part numbered past the parts of the file (I1), so the upload holds no more than the declared size.
     *
     * @return array{string, string}|null the path and the message of the violation, null for none
     */
    public function beyond(int $partCount): ?array
    {
        \assert(\is_array($this->parts));
        foreach ($this->parts as $index => $part) {
            \assert(\is_array($part) && \is_int($part['number']));
            if ($part['number'] > $partCount) {
                return ['parts['.$index.'].number', \sprintf(self::BEYOND, $partCount)];
            }
        }

        return null;
    }

    /**
     * @return array<int, string> number => SHA-256 in base64
     */
    public function parts(): array
    {
        \assert(\is_array($this->parts) && array_is_list($this->parts));

        /** @var list<array<string, mixed>> $parts */
        $parts = $this->parts;

        return ImportParts::byNumber($parts, 'sha256');
    }

    private static function isSha256(mixed $value): bool
    {
        return \is_string($value) && 44 === \strlen($value) && 32 === \strlen((string) base64_decode($value, true));
    }
}
