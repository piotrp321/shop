<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * The position after a job in the list of jobs (from the newest): its creation moment and id, encoded for the API.
 */
final readonly class ExportListCursor
{
    public function __construct(
        public \DateTimeImmutable $createdAt,
        public string $id,
    ) {
    }

    public function encode(): string
    {
        return rtrim(strtr(base64_encode($this->createdAt->format('Y-m-d\TH:i:s.uP').'|'.$this->id), '+/', '-_'), '=');
    }

    /**
     * @throws InvalidExportListCursor
     */
    public static function decode(string $cursor): self
    {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        $parts = false === $decoded ? [] : explode('|', $decoded);
        $moment = 2 === \count($parts) ? \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $parts[0]) : false;
        if (false === $moment || 1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $parts[1])) {
            throw new InvalidExportListCursor();
        }

        return new self($moment, $parts[1]);
    }
}
