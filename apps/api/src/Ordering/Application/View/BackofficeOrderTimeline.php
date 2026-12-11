<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * The timeline of an order in the panel (docs/features/admin-tools/spec.md, N5): the history of the statuses, the
 * returns, the restocks of the returns and the internal notes as one line, oldest first. The history keeps the order
 * of its positions; a return goes before the change of the status it made (the same moment), a restock after its
 * return. The notes keep the order they were added in and go between them by their moment: a note goes before the
 * entry that is later than it, so at the same moment the other entry comes first.
 */
final class BackofficeOrderTimeline
{
    /**
     * @param list<StatusChangeView> $history in the order of its positions
     * @param list<OrderNoteView>    $notes   in the order they were added
     * @param list<OrderReturnView>  $returns by sequence
     *
     * @return list<StatusChangeView|OrderNoteView|OrderReturnView|ReturnRestockView>
     */
    public static function of(array $history, array $notes, array $returns = []): array
    {
        $entries = [];
        foreach ($returns as $return) {
            $entries[] = $return;
            if (null !== $return->restock) {
                $entries[] = $return->restock;
            }
        }
        // Stable: the returns and restocks keep their order among themselves, and a return or restock goes before
        // a change of the history at the same moment.
        usort($entries, static fn (OrderReturnView|ReturnRestockView $left, OrderReturnView|ReturnRestockView $right): int => self::moment($left) <=> self::moment($right));
        $merged = [];
        $next = 0;
        foreach ($history as $change) {
            while (isset($entries[$next]) && self::moment($entries[$next]) <= $change->occurredAt) {
                $merged[] = $entries[$next++];
            }
            $merged[] = $change;
        }
        $merged = [...$merged, ...\array_slice($entries, $next)];

        $timeline = [];
        $note = 0;
        foreach ($merged as $entry) {
            $moment = self::moment($entry);
            while (isset($notes[$note]) && $notes[$note]->occurredAt < $moment) {
                $timeline[] = $notes[$note++];
            }
            $timeline[] = $entry;
        }

        return [...$timeline, ...\array_slice($notes, $note)];
    }

    private static function moment(StatusChangeView|OrderReturnView|ReturnRestockView $entry): \DateTimeImmutable
    {
        return match (true) {
            $entry instanceof OrderReturnView => $entry->registeredAt,
            $entry instanceof ReturnRestockView => $entry->restockedAt,
            default => $entry->occurredAt,
        };
    }
}
