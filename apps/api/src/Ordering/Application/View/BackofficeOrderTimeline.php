<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * The timeline of an order in the panel (docs/features/admin-tools/spec.md, N5): the history of the statuses and the
 * internal notes as one line, oldest first. Both come in their own order (the history by its position, the notes as
 * they were added) and keep it: a note goes before the change of the status that is later than it, so at the same
 * moment the change comes first.
 */
final class BackofficeOrderTimeline
{
    /**
     * @param list<StatusChangeView> $history in the order of its positions
     * @param list<OrderNoteView>    $notes   in the order they were added
     *
     * @return list<StatusChangeView|OrderNoteView>
     */
    public static function of(array $history, array $notes): array
    {
        $timeline = [];
        $note = 0;
        foreach ($history as $change) {
            while (isset($notes[$note]) && $notes[$note]->occurredAt < $change->occurredAt) {
                $timeline[] = $notes[$note++];
            }
            $timeline[] = $change;
        }

        return [...$timeline, ...\array_slice($notes, $note)];
    }
}
