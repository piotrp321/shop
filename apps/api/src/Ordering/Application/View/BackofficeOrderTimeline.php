<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * The timeline of an order in the panel (docs/features/admin-tools/spec.md, N5): the history of the statuses, the
 * restock of a returned order and the internal notes as one line, oldest first. The history keeps the order of its
 * positions and the restock follows it (it comes after the return); the notes keep the order they were added in and go
 * between them by their moment: a note goes before the entry that is later than it, so at the same moment the change
 * or the restock comes first.
 */
final class BackofficeOrderTimeline
{
    /**
     * @param list<StatusChangeView> $history in the order of its positions
     * @param list<OrderNoteView>    $notes   in the order they were added
     *
     * @return list<StatusChangeView|OrderNoteView|ReturnRestockView>
     */
    public static function of(array $history, array $notes, ?ReturnRestockView $restock = null): array
    {
        $timeline = [];
        $note = 0;
        foreach (null === $restock ? $history : [...$history, $restock] as $entry) {
            $moment = $entry instanceof ReturnRestockView ? $entry->restockedAt : $entry->occurredAt;
            while (isset($notes[$note]) && $notes[$note]->occurredAt < $moment) {
                $timeline[] = $notes[$note++];
            }
            $timeline[] = $entry;
        }

        return [...$timeline, ...\array_slice($notes, $note)];
    }
}
