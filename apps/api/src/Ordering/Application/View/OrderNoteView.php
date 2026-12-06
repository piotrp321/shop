<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * An internal note of a staff member on an order, for the timeline of the panel (docs/features/admin-tools/spec.md, N5).
 */
final readonly class OrderNoteView
{
    public function __construct(
        public string $noteId,
        public string $text,
        public \DateTimeImmutable $occurredAt,
        public string $staffId,
        public string $staffUsername,
    ) {
    }
}
