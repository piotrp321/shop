<script setup lang="ts">
import type { components } from "@/api/schema";
import { Badge } from "@/components/ui/badge";
import { formatDateTime } from "@/prices/format";
import { actorLabel, statusLabel } from "./format";

type Entry =
  | components["schemas"]["BackofficeOrderTimelineStatus"]
  | components["schemas"]["BackofficeOrderTimelineNote"]
  | components["schemas"]["BackofficeOrderTimelineReturn"]
  | components["schemas"]["BackofficeOrderTimelineRestock"]
  | components["schemas"]["BackofficeOrderTimelineDetails"];
type DetailsChange = components["schemas"]["BackofficeOrderTimelineDetails"]["changes"][number];

/** The names of the fields of a correction of the details (docs/features/order-edit/spec.md). */
const FIELD_LABELS: Record<DetailsChange["field"], string> = {
  email: "E-mail",
  fullName: "Imię i nazwisko",
  phone: "Telefon",
  street: "Ulica",
  postalCode: "Kod pocztowy",
  city: "Miejscowość",
  pickupPoint: "Punkt odbioru",
  billingType: "Faktura dla",
  billingName: "Faktura: nazwa",
  billingNip: "Faktura: NIP",
  billingStreet: "Faktura: ulica",
  billingPostalCode: "Faktura: kod pocztowy",
  billingCity: "Faktura: miejscowość",
};
const BILLING_TYPES: Record<string, string> = { company: "Firma", person: "Osoba prywatna" };

/** A value of a change: „—” for none (also after the retention removed it), the kind of the invoice in words. */
function changeValue(change: DetailsChange, value: string | null): string {
  if (value === null) {
    return "—";
  }
  return change.field === "billingType" ? (BILLING_TYPES[value] ?? value) : value;
}
type Line = components["schemas"]["BackofficeOrderLine"];
type Return = components["schemas"]["BackofficeOrderReturn"];

/**
 * The timeline of an order (docs/features/admin-screens/spec.md, „Oś czasu”; docs/features/admin-tools/spec.md, N7):
 * the entries in the order of the API, oldest first, with nothing added and nothing sorted. A change of the status has
 * the time (`<time>`), the change („Opłacone → Wysłane”; the first entry, from `null`, is only the status it started
 * in), who made it and the note; an internal note has the time, the staff member and the text with its lines kept.
 * A return (docs/features/order-management/spec.md) has its number, when, who, the returned pieces of each line and the
 * note; the restock of a return has the same number, when, who, the pieces put back on the stock of each line and the
 * note. The pieces come from the return of the entry in `returns` and the names from `lines`. A correction of the
 * details (docs/features/order-edit/spec.md) has when, who and every changed field as „pole: przed → po”.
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
  <!-- The activity of Paces: the time on the left, a dot on a dashed line, the entry on the right. -->
  <ol class="flex flex-col">
    <template
      v-for="(entry, index) in timeline"
      :key="entry.type === 'note' ? entry.noteId : entry.type === 'return' || entry.type === 'restock' ? `${entry.type}-${entry.returnId}` : `${entry.type}-${index}`"
    >
      <li
        v-if="entry.type === 'note'"
        data-testid="timeline-note"
        class="group flex gap-x-3"
      >
        <div class="w-15 shrink-0 pt-0.5 text-right md:w-25">
          <time
            data-testid="history-at"
            :datetime="entry.occurredAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.occurredAt) }}</time>
        </div>
        <div
          aria-hidden="true"
          class="relative -ms-px after:absolute after:start-1/2 after:top-4 after:bottom-0 after:w-px after:border-e after:border-dashed after:border-separator group-last:after:hidden"
        >
          <div class="relative z-10 flex items-center justify-center pt-1">
            <span class="size-3.5 rounded-full bg-muted-foreground" />
          </div>
        </div>
        <div class="flex min-w-0 flex-1 flex-col gap-1 pb-7.5 group-last:pb-0">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <span class="text-sm font-semibold">Notatka wewnętrzna</span>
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
        </div>
      </li>
      <li
        v-else-if="entry.type === 'return'"
        data-testid="history-return"
        class="group flex gap-x-3"
      >
        <div class="w-15 shrink-0 pt-0.5 text-right md:w-25">
          <time
            data-testid="history-at"
            :datetime="entry.occurredAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.occurredAt) }}</time>
        </div>
        <div
          aria-hidden="true"
          class="relative -ms-px after:absolute after:start-1/2 after:top-4 after:bottom-0 after:w-px after:border-e after:border-dashed after:border-separator group-last:after:hidden"
        >
          <div class="relative z-10 flex items-center justify-center pt-1">
            <span class="size-3.5 rounded-full bg-primary" />
          </div>
        </div>
        <div class="flex min-w-0 flex-1 flex-col gap-1 pb-7.5 group-last:pb-0">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <span
              data-testid="history-return-title"
              class="text-sm font-semibold"
            >Zwrot {{ entry.sequence }}</span>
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
        </div>
      </li>
      <li
        v-else-if="entry.type === 'restock'"
        data-testid="history-restock"
        class="group flex gap-x-3"
      >
        <div class="w-15 shrink-0 pt-0.5 text-right md:w-25">
          <time
            data-testid="history-at"
            :datetime="entry.restockedAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.restockedAt) }}</time>
        </div>
        <div
          aria-hidden="true"
          class="relative -ms-px after:absolute after:start-1/2 after:top-4 after:bottom-0 after:w-px after:border-e after:border-dashed after:border-separator group-last:after:hidden"
        >
          <div class="relative z-10 flex items-center justify-center pt-1">
            <span class="size-3.5 rounded-full bg-primary" />
          </div>
        </div>
        <div class="flex min-w-0 flex-1 flex-col gap-1 pb-7.5 group-last:pb-0">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <span
              data-testid="history-restock-title"
              class="text-sm font-semibold"
            >Przyjęto na stan towar zwrotu {{ entry.sequence }}</span>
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
        </div>
      </li>
      <li
        v-else-if="entry.type === 'details'"
        data-testid="history-details"
        class="group flex gap-x-3"
      >
        <div class="w-15 shrink-0 pt-0.5 text-right md:w-25">
          <time
            data-testid="history-at"
            :datetime="entry.occurredAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.occurredAt) }}</time>
        </div>
        <div
          aria-hidden="true"
          class="relative -ms-px after:absolute after:start-1/2 after:top-4 after:bottom-0 after:w-px after:border-e after:border-dashed after:border-separator group-last:after:hidden"
        >
          <div class="relative z-10 flex items-center justify-center pt-1">
            <span class="size-3.5 rounded-full bg-muted-foreground" />
          </div>
        </div>
        <div class="flex min-w-0 flex-1 flex-col gap-1 pb-7.5 group-last:pb-0">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <span class="text-sm font-semibold">Zmiana danych</span>
          </div>
          <p class="text-sm">
            <span class="text-muted-foreground">Kto: </span><span data-testid="history-actor">{{ entry.staffUsername }}</span>
          </p>
          <ul class="text-sm">
            <li
              v-for="change in entry.changes"
              :key="change.field"
              data-testid="history-details-change"
              class="break-words"
            >
              <span class="text-muted-foreground">{{ FIELD_LABELS[change.field] }}: </span>{{ changeValue(change, change.before) }} → {{ changeValue(change, change.after) }}
            </li>
          </ul>
        </div>
      </li>
      <li
        v-else
        data-testid="history-row"
        class="group flex gap-x-3"
      >
        <div class="w-15 shrink-0 pt-0.5 text-right md:w-25">
          <time
            data-testid="history-at"
            :datetime="entry.occurredAt"
            class="text-xs text-muted-foreground"
          >{{ formatDateTime(entry.occurredAt) }}</time>
        </div>
        <div
          aria-hidden="true"
          class="relative -ms-px after:absolute after:start-1/2 after:top-4 after:bottom-0 after:w-px after:border-e after:border-dashed after:border-separator group-last:after:hidden"
        >
          <div class="relative z-10 flex items-center justify-center pt-1">
            <span class="size-3.5 rounded-full bg-primary" />
          </div>
        </div>
        <div class="flex min-w-0 flex-1 flex-col gap-1 pb-7.5 group-last:pb-0">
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
        </div>
      </li>
    </template>
  </ol>
</template>
