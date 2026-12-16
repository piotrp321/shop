<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

use App\Shared\Domain\CursorText;

/**
 * The keyset of the audit trail, newest first: the moment and the id of the last entry of a page.
 */
final readonly class AuditEntryCursor
{
    public function __construct(public \DateTimeImmutable $at, public string $id)
    {
    }

    /**
     * @throws InvalidAuditEntryCursor
     */
    public static function decode(string $text): self
    {
        $data = CursorText::decode($text, ['t', 'i']) ?? throw new InvalidAuditEntryCursor();
        if (!CursorText::isUuid($data['i'])) {
            throw new InvalidAuditEntryCursor();
        }
        $at = CursorText::decodeMoment($data['t'], CursorText::SECONDS) ?? throw new InvalidAuditEntryCursor();

        return new self($at, $data['i']);
    }

    public static function after(AuditEntryView $entry): self
    {
        return new self($entry->occurredAt, $entry->id);
    }

    public function encode(): string
    {
        return CursorText::encode(['t' => CursorText::moment($this->at, CursorText::SECONDS), 'i' => $this->id]);
    }
}
