<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

/**
 * What a batch of an import holds after its claim (I11): the lease token and the position of the phase, or only the
 * mark that the job was cancelled, so the batch cleans up after it.
 */
final readonly class ImportClaim
{
    /**
     * @param array<array-key, mixed> $header as the type stored it
     */
    public function __construct(
        public bool $cancelled,
        public string $token,
        public string $type,
        public array $header,
        public int $size,
        public int $byteOffset,
        public int $rowNumber,
        public int $rows,
        public string $staffId,
        public string $staffName,
    ) {
    }

    public static function cancelled(string $type): self
    {
        return new self(true, '', $type, [], 0, 0, 0, 0, '', '');
    }
}
