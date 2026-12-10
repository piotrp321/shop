<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\ListedReturnRequest;
use App\Shared\Domain\CursorText;

/**
 * The position after a request in the list of the panel: (submitted_at, id) ascending for the waiting requests,
 * descending otherwise. Handed out as opaque text (CursorText) of `{"s": "asc"|"desc", "v": moment in seconds, "i": id}`;
 * a cursor of one direction is no cursor of the other.
 */
final readonly class BackofficeReturnRequestCursor
{
    private function __construct(
        public bool $ascending,
        public \DateTimeImmutable $submittedAt,
        public string $id,
    ) {
    }

    public static function after(ListedReturnRequest $request, bool $ascending): self
    {
        return new self($ascending, $request->submittedAt, $request->id);
    }

    /**
     * @throws InvalidBackofficeOrderCursor also for a cursor of the other direction
     */
    public static function decode(string $text, bool $ascending): self
    {
        $data = CursorText::decode($text, ['s', 'v', 'i']) ?? throw new InvalidBackofficeOrderCursor();
        if (self::direction($ascending) !== $data['s'] || !CursorText::isUuid($data['i'])) {
            throw new InvalidBackofficeOrderCursor();
        }

        return new self($ascending, CursorText::decodeMoment($data['v'], CursorText::SECONDS) ?? throw new InvalidBackofficeOrderCursor(), $data['i']);
    }

    public function encode(): string
    {
        return CursorText::encode(['s' => self::direction($this->ascending), 'v' => CursorText::moment($this->submittedAt, CursorText::SECONDS), 'i' => $this->id]);
    }

    private static function direction(bool $ascending): string
    {
        return $ascending ? 'asc' : 'desc';
    }
}
