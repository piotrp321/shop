<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Export;

/**
 * What a batch took with its claim (E7): the state of the job after the previous batch, or a cancelled job to clean up.
 */
final readonly class ExportClaim
{
    /**
     * @param array<string, string>     $filters
     * @param array<string, mixed>|null $cursor
     * @param array<array-key, string>  $parts
     */
    public function __construct(
        public string $token,
        public string $type,
        public array $filters,
        public ?array $cursor,
        public ?string $uploadId,
        public array $parts,
        public int $rows,
        public int $size,
        public string $fileName,
        public \DateTimeImmutable $startedAt,
        public bool $cancelled = false,
    ) {
    }

    /**
     * @param array<string, mixed> $cursor
     */
    public static function cancelled(string $type, ?string $uploadId, array $cursor): self
    {
        return new self('', $type, [], [] === $cursor ? null : $cursor, $uploadId, [], 0, 0, '', new \DateTimeImmutable(), true);
    }
}
