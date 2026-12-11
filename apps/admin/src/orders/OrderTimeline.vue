<script setup lang="ts">
import type { components } from "@/api/schema";
import { Badge } from "@/components/ui/badge";
import { formatDateTime } from "@/prices/format";
import { actorLabel, statusLabel } from "./format";

type Entry =
  | components["schemas"]["BackofficeOrderTimelineStatus"]
  | components["schemas"]["BackofficeOrderTimelineNote"]
  | components["schemas"]["BackofficeOrderTimelineReturn"]
  | components["schemas"]["BackofficeOrderTimelineRestock"];
type Line = components["schemas"]["BackofficeOrderLine"];
type Return = components["schemas"]["BackofficeOrderReturn"];

/**
 * The timeline of an order (docs/features/admin-screens/spec.md, „Oś czasu”; docs/features/admin-tools/spec.md, N7):
 * the entries in the order of the API, oldest first, with nothing added and nothing sorted. A change of the status has
 * the time (`<time>`), the change („Opłacone → Wysłane”; the first entry, from `null`, is only the status it started
 * in), who made it and the note; an internal note has the time, the staff member and the text with its lines kept.
 * A return (docs/features/order-management/spec.md) has its number, when, who, the returned pieces of each line and the
 * note; the restock of a return has the same number, when, who, the pieces put back on the stock of each line and the
 * note. The pieces come from the return of the entry in `returns` and the names from `lines`.
 */
const props = withDefaults(defineProps<{ timeline: Entry[]; lines?: Line[]; returns?: Return[] }>(), { lines: () => [], returns: () => [] });

function lineName(variantId: string): string {
  const line = props.lines.find((candidate) => candidate.variantId === variantId);
  if (line === undefined) {
    return variantId;
  }
  return line.variantLabel ? `${line.productName} (${line.variantLabel})` : line.productName;
}

function returnLines(returnId: string): Return["lines"] {
  return props.returns.find((candidate) => candidate.returnId === returnId)?.lines ?? [];
}
</script>

<template>
  <ol class="flex flex-col gap-5 border-l border-separator pl-5">
    <template
      v-for="(entry, index) in timeline"
      :key="entry.type === 'note' ? entry.noteId : entry.type === 'return' || entry.type === 'restock' ? `${entry.type}-${entry.returnId}` : index"
    >
      <li
        v-if="entry.type === 'note'"
        data-testid="timeline-note"
        class="relative flex flex-col gap-1"
      >
        <span
          aria-hidden="true"
          class="absolute top-1.5 -left-[1.6875rem] size-2.5 rounded-full bg-muted-foreground"
        />
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
          <span class="text-sm font-semibold">Notatka wewnętrzna</span>
          <time
            data-testid="history-at"
            :datetime="entry.occurredAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.occurredAt) }}</time>
        </div>
        <p class="text-sm">
          <span class="text-muted-foreground">Kto: </span><span data-testid="history-actor">{{ entry.staffUsername }}</span>
        </p>
        <p
          data-testid="timeline-note-text"
          class="text-sm break-words whitespace-pre-line"
        >
          {{ entry.text }}
        </p>
      </li>
      <li
        v-else-if="entry.type === 'return'"
        data-testid="history-return"
        class="relative flex flex-col gap-1"
      >
        <span
          aria-hidden="true"
          class="absolute top-1.5 -left-[1.6875rem] size-2.5 rounded-full bg-primary"
        />
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
          <span
            data-testid="history-return-title"
            class="text-sm font-semibold"
          >Zwrot {{ entry.sequence }}</span>
          <time
            data-testid="history-at"
            :datetime="entry.occurredAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.occurredAt) }}</time>
        </div>
        <p class="text-sm">
          <span class="text-muted-foreground">Kto: </span><span data-testid="history-actor">{{ entry.staffUsername }}</span>
        </p>
        <ul class="text-sm">
          <li
            v-for="line in returnLines(entry.returnId)"
            :key="line.variantId"
            data-testid="history-return-line"
            class="break-words"
          >
            {{ lineName(line.variantId) }}: {{ line.quantity }} szt.
          </li>
        </ul>
        <p
          data-testid="history-note"
          class="text-sm break-words whitespace-pre-line"
        >
          {{ entry.note }}
        </p>
      </li>
      <li
        v-else-if="entry.type === 'restock'"
        data-testid="history-restock"
        class="relative flex flex-col gap-1"
      >
        <span
          aria-hidden="true"
          class="absolute top-1.5 -left-[1.6875rem] size-2.5 rounded-full bg-primary"
        />
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
          <span
            data-testid="history-restock-title"
            class="text-sm font-semibold"
          >Przyjęto na stan towar zwrotu {{ entry.sequence }}</span>
          <time
            data-testid="history-at"
            :datetime="entry.restockedAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.restockedAt) }}</time>
        </div>
        <p class="text-sm">
          <span class="text-muted-foreground">Kto: </span><span data-testid="history-actor">{{ entry.staffUsername }}</span>
        </p>
        <ul class="text-sm">
          <li
            v-for="line in returnLines(entry.returnId)"
            :key="line.variantId"
            data-testid="history-restock-line"
            class="break-words"
          >
            {{ lineName(line.variantId) }}: {{ line.restockedQuantity ?? 0 }} z {{ line.quantity }}
          </li>
        </ul>
        <p
          v-if="entry.note"
          data-testid="history-note"
          class="text-sm break-words whitespace-pre-line"
        >
          {{ entry.note }}
        </p>
      </li>
      <li
        v-else
        data-testid="history-row"
        class="relative flex flex-col gap-1"
      >
        <span
          aria-hidden="true"
          class="absolute top-1.5 -left-[1.6875rem] size-2.5 rounded-full bg-primary"
        />
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
          <span
            data-testid="history-change"
            class="inline-flex flex-wrap items-center gap-1.5"
          >
            <Badge
              v-if="entry.from"
              :variant="statusLabel(entry.from).variant"
            >{{ statusLabel(entry.from).label }}</Badge>
            <template v-if="entry.from">{{ " → " }}</template>
            <Badge :variant="statusLabel(entry.to).variant">{{ statusLabel(entry.to).label }}</Badge>
          </span>
          <time
            data-testid="history-at"
            :datetime="entry.occurredAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.occurredAt) }}</time>
        </div>
        <p class="text-sm">
          <span class="text-muted-foreground">Kto: </span><span data-testid="history-actor">{{ actorLabel(entry) }}</span>
        </p>
        <p
          v-if="entry.note"
          data-testid="history-note"
          class="text-sm break-words whitespace-pre-line"
        >
          {{ entry.note }}
        </p>
      </li>
    </template>
  </ol>
</template>
