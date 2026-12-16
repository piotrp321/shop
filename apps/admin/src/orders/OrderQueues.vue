<script setup lang="ts">
import { AlertTriangle, ClipboardList, Hourglass, MessageSquareWarning, PackageCheck, RefreshCw } from "lucide-vue-next";
import { computed, type Component } from "vue";
import { RouterLink, type RouteLocationRaw } from "vue-router";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { formatCount } from "@/dashboard/todo";
import type { useOrderQueues } from "./useOrderQueues";

/**
 * The cards over the order list (OrderStatisticWidget of Paces: the number, a filled round icon, the title in capitals;
 * without the change badge, the API has no comparison). Each card is a link that sets the filter of the list. A card
 * whose count the role does not get is not shown and the row has as many columns as it has cards. The state of the counts
 * is their own: loading is a row of skeletons, an error a line with „Spróbuj ponownie”; the table never waits. `tiles`
 * picks the cards and their order (the order list has its own default, the request list the queues of the requests).
 */
type TileKey = "paidToShip" | "awaitingPayment" | "pendingRefunds" | "overdueRefunds" | "returnRequests" | "overdueComplaints";

const props = withDefaults(defineProps<{ queues: ReturnType<typeof useOrderQueues>; tiles?: TileKey[]; label?: string }>(), {
  tiles: () => ["paidToShip", "awaitingPayment", "pendingRefunds", "overdueRefunds", "returnRequests"],
  label: "Kolejki zamówień",
});

interface Tile {
  key: TileKey;
  title: string;
  icon: Component;
  // The filled circle of Paces (bg-primary, bg-warning, ...), whole class names so that Tailwind finds them.
  circle: string;
  to: RouteLocationRaw;
  testId: string;
}

const TILES: Tile[] = [
  { key: "paidToShip", title: "Opłacone do wysłania", icon: PackageCheck, circle: "bg-primary", to: { name: "orders", query: { status: "paid" } }, testId: "queue-paid" },
  { key: "awaitingPayment", title: "Oczekuje na płatność", icon: Hourglass, circle: "bg-status-warning", to: { name: "orders", query: { status: "new" } }, testId: "queue-awaiting" },
  { key: "pendingRefunds", title: "Zwroty pieniędzy", icon: RefreshCw, circle: "bg-kpi-teal", to: { name: "orders", query: { refund: "pending" } }, testId: "queue-refunds" },
  { key: "overdueRefunds", title: "Zwroty po terminie", icon: AlertTriangle, circle: "bg-status-danger", to: { name: "orders", query: { refund: "overdue" } }, testId: "queue-overdue" },
  { key: "returnRequests", title: "Zgłoszenia do decyzji", icon: ClipboardList, circle: "bg-status-success", to: { name: "return-requests" }, testId: "queue-return-requests" },
  // The complaints past their term are the oldest of the queue, which is in the order of submission: at its top.
  { key: "overdueComplaints", title: "Reklamacje po terminie", icon: MessageSquareWarning, circle: "bg-status-danger", to: { name: "return-requests", query: { kind: "complaint" } }, testId: "queue-overdue-complaints" },
];

const visible = computed(() =>
  props.tiles.flatMap((key) => TILES.filter((tile) => tile.key === key)).flatMap((tile) => {
    const count = props.queues.data.value?.[tile.key] ?? null;
    return count === null ? [] : [{ tile, value: formatCount(count) }];
  }),
);
// Whole class names, so that Tailwind finds them.
const COLUMNS = ["", "lg:grid-cols-1", "lg:grid-cols-2", "lg:grid-cols-3", "lg:grid-cols-4", "lg:grid-cols-5"] as const;
</script>

<template>
  <section
    :aria-label="label"
    data-testid="order-queues"
  >
    <div
      v-if="queues.loading.value"
      data-testid="queues-loading"
      :class="['grid grid-cols-1 gap-2.5 md:grid-cols-2', COLUMNS[tiles.length]]"
    >
      <Skeleton
        v-for="index in tiles.length"
        :key="index"
        class="h-32 rounded-lg"
      />
    </div>
    <div
      v-else-if="queues.error.value"
      role="alert"
      data-testid="queues-error"
      class="flex flex-wrap items-center gap-3 rounded-lg border border-destructive bg-card px-4 py-3 text-sm text-destructive"
    >
      <span>{{ queues.error.value }}</span>
      <Button
        type="button"
        variant="outline"
        size="sm"
        data-testid="queues-retry"
        @click="queues.retry"
      >
        Spróbuj ponownie
      </Button>
    </div>
    <div
      v-else
      :class="['grid grid-cols-1 gap-2.5 md:grid-cols-2', COLUMNS[visible.length]]"
    >
      <RouterLink
        v-for="entry in visible"
        :key="entry.tile.key"
        :to="entry.tile.to"
        :data-testid="entry.tile.testId"
        class="block rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
      >
        <Card
          data-testid="stat-card"
          class="h-full gap-0 p-5 transition-shadow hover:shadow-md"
        >
          <div class="mb-5 flex items-center justify-between gap-3">
            <span
              data-testid="stat-value"
              class="text-xl font-medium text-heading tabular-nums"
            >{{ entry.value }}</span>
            <span
              :class="['flex size-9 shrink-0 items-center justify-center rounded-full text-primary-foreground', entry.tile.circle]"
              aria-hidden="true"
            >
              <component
                :is="entry.tile.icon"
                class="size-5.5"
              />
            </span>
          </div>
          <h2 class="text-xs font-bold uppercase text-heading">
            {{ entry.tile.title }}
          </h2>
        </Card>
      </RouterLink>
    </div>
  </section>
</template>
