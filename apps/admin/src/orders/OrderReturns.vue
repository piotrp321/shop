<script setup lang="ts">
import type { components } from "@/api/schema";
import { Badge } from "@/components/ui/badge";
import { formatDateTime, formatMoney } from "@/prices/format";

type Return = components["schemas"]["BackofficeOrderReturn"];
type Line = components["schemas"]["BackofficeOrderLine"];

/**
 * The returns of an order (docs/features/order-management/spec.md), oldest first, as the API gives them: the number,
 * when and who registered it, the note, the returned pieces of each line, its refund (amount, due date, made or to do)
 * and the restock of its goods. The actions on them are in „Akcje”.
 */
const props = defineProps<{ returns: Return[]; lines: Line[]; paymentId: string | null }>();

function lineName(variantId: string): string {
  const line = props.lines.find((candidate) => candidate.variantId === variantId);
  if (line === undefined) {
    return variantId;
  }
  return line.variantLabel ? `${line.productName} (${line.variantLabel})` : line.productName;
}
</script>

<template>
  <ol class="flex flex-col gap-5">
    <li
      v-for="item in returns"
      :key="item.returnId"
      data-testid="order-return"
      class="flex flex-col gap-2 border-t border-separator pt-4 first:border-t-0 first:pt-0"
    >
      <h3
        data-testid="order-return-title"
        class="text-sm font-semibold"
      >
        Zwrot {{ item.sequence }}
      </h3>
      <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm">
        <dt class="text-muted-foreground">
          Przyjęty
        </dt>
        <dd
          data-testid="order-return-registered"
          class="min-w-0 break-words"
        >
          {{ formatDateTime(item.registeredAt) }}, {{ item.staffUsername }}
        </dd>
        <dt class="text-muted-foreground">
          Sztuki
        </dt>
        <dd class="min-w-0">
          <ul>
            <li
              v-for="line in item.lines"
              :key="line.variantId"
              data-testid="order-return-line"
              class="break-words"
            >
              {{ lineName(line.variantId) }}: <span class="tabular-nums">{{ line.quantity }} szt.</span>
            </li>
          </ul>
        </dd>
        <dt class="text-muted-foreground">
          Notatka
        </dt>
        <dd
          data-testid="order-return-note"
          class="min-w-0 break-words whitespace-pre-line"
        >
          {{ item.note }}
        </dd>
        <dt class="text-muted-foreground">
          Kwota
        </dt>
        <dd
          data-testid="order-return-refund-amount"
          class="min-w-0 tabular-nums"
        >
          {{ formatMoney(item.refund.amount, item.refund.currency) }}
        </dd>
        <dt class="text-muted-foreground">
          Termin
        </dt>
        <dd class="flex min-w-0 flex-wrap items-center gap-2">
          <span data-testid="order-return-refund-due">{{ formatDateTime(item.refund.dueAt) }}</span>
          <Badge
            v-if="item.refund.overdue"
            data-testid="order-return-refund-overdue"
            variant="danger"
          >
            Po terminie
          </Badge>
        </dd>
        <dt class="text-muted-foreground">
          Zwrot pieniędzy
        </dt>
        <dd
          data-testid="order-return-refund-state"
          class="min-w-0 break-words"
        >
          <template v-if="item.refund.completedAt">
            Wykonany {{ formatDateTime(item.refund.completedAt) }}<span v-if="item.refund.completedByUsername">, {{ item.refund.completedByUsername }}</span>
          </template>
          <template v-else>
            Do wykonania
          </template>
        </dd>
        <template v-if="item.refund.note">
          <dt class="text-muted-foreground">
            Notatka zwrotu pieniędzy
          </dt>
          <dd
            data-testid="order-return-refund-note"
            class="min-w-0 break-words whitespace-pre-line"
          >
            {{ item.refund.note }}
          </dd>
        </template>
        <dt class="text-muted-foreground">
          Towar
        </dt>
        <dd
          data-testid="order-return-restock"
          class="min-w-0 break-words"
        >
          <template v-if="item.restock">
            Przyjęty na stan {{ formatDateTime(item.restock.restockedAt) }}, {{ item.restock.staffUsername }}
          </template>
          <template v-else>
            Czeka na przyjęcie na stan
          </template>
        </dd>
      </dl>
    </li>
  </ol>
  <p
    v-if="paymentId && returns.some((item) => item.refund.completedAt === null)"
    class="mt-4 text-sm"
  >
    <span class="text-muted-foreground">Płatność do zwrotu: </span><span
      data-testid="order-returns-payment-id"
      class="font-mono text-xs break-all"
    >{{ paymentId }}</span>
  </p>
</template>
