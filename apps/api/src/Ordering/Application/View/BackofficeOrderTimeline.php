<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * The timeline of an order in the panel (docs/features/admin-tools/spec.md, N5): the history of the statuses, the
 * returns, the restocks of the returns, the changes of the details (docs/features/order-edit/spec.md, E6) and the
 * internal notes as one line, oldest first. The history keeps the order of its positions; a return goes before the
 * change of the status it made (the same moment), a restock after its return, a change of the details by its moment. The notes keep the order they were added in and go between them by their moment: a note goes before the
 * entry that is later than it, so at the same moment the other entry comes first.
 */
final class BackofficeOrderTimeline
{
    /**
     * @param list<StatusChangeView>       $history        in the order of its positions
     * @param list<OrderNoteView>          $notes          in the order they were added
     * @param list<OrderReturnView>        $returns        by sequence
     * @param list<OrderDetailsChangeView> $detailsHistory oldest first
     *
     * @return list<StatusChangeView|OrderNoteView|OrderReturnView|ReturnRestockView|OrderDetailsChangeView>
     */
    public static function of(array $history, array $notes, array $returns = [], array $detailsHistory = []): array
    {
        $entries = [];
        foreach ($returns as $return) {
            $entries[] = $return;
            if (null !== $return->restock) {
                $entries[] = $return->restock;
            }
        }
        $entries = [...$entries, ...$detailsHistory];
        // Stable: the returns, restocks and changes of the details keep their order among themselves, and each goes
        // before a change of the history at the same moment.
        usort($entries, static fn (OrderReturnView|ReturnRestockView|OrderDetailsChangeView $left, OrderReturnView|ReturnRestockView|OrderDetailsChangeView $right): int => self::moment($left) <=> self::moment($right));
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

    private static function moment(StatusChangeView|OrderReturnView|ReturnRestockView|OrderDetailsChangeView $entry): \DateTimeImmutable
    {
        return match (true) {
            $entry instanceof OrderReturnView => $entry->registeredAt,
            $entry instanceof ReturnRestockView => $entry->restockedAt,
            default => $entry->occurredAt,
        };
    }
}
