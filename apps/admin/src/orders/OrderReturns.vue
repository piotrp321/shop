<script setup lang="ts">
import { CircleCheck, ClipboardList, FileText, PackageCheck } from "lucide-vue-next";
import { computed } from "vue";
import type { components } from "@/api/schema";
import { can } from "@/auth/permissions";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import { Badge } from "@/components/ui/badge";
import { TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { formatDateTime, formatMoney } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";

type Return = components["schemas"]["BackofficeOrderReturn"];
type Line = components["schemas"]["BackofficeOrderLine"];
type Document = components["schemas"]["BackofficeInvoiceDocument"];

/**
 * The returns of an order (docs/features/order-management/spec.md), oldest first, as the API gives them, in a table
 * with the actions in the row (S11): the number, when and who registered it, the note, the returned pieces of each line,
 * its refund (amount, due date, made or to do), the restock of its goods, its request and its invoice correction (the
 * n-th correction of a return is the one of the n-th return, as the API numbers it in `returnSequence`).
 */
const props = defineProps<{
  returns: Return[];
  lines: Line[];
  paymentId: string | null;
  /** The documents of the order, null while they are not read or the staff member may not see them. */
  documents: Document[] | null;
  /** The ids of the returns whose refund the staff member may mark made and the ones they may restock. */
  refundable: string[];
  restockable: string[];
}>();

const emit = defineEmits<{ refund: [item: Return, trigger: HTMLElement]; restock: [item: Return, trigger: HTMLElement] }>();

// The link to the request needs the permission of its screen; the return itself is the order's.
const auth = useAuthStore();
const seesRequests = computed(() => can(auth.staff, "returns.view"));

const HEAD = "px-2 text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase";

function lineName(variantId: string): string {
  const line = props.lines.find((candidate) => candidate.variantId === variantId);
  if (line === undefined) {
    return variantId;
  }
  return line.variantLabel ? `${line.productName} (${line.variantLabel})` : line.productName;
}

const correctionOf = (item: Return): Document | undefined => props.documents?.find((document) => document.returnSequence === item.sequence);

function actionsOf(item: Return): RowAction[] {
  const actions: RowAction[] = [];
  if (props.refundable.includes(item.returnId)) {
    actions.push({ key: "refund", label: "Oznacz zwrot pieniędzy jako wykonany", icon: CircleCheck, testid: `complete-return-refund-${item.sequence}` });
  }
  if (props.restockable.includes(item.returnId)) {
    actions.push({ key: "restock", label: "Przyjmij towar na stan", icon: PackageCheck, testid: `restock-return-${item.sequence}` });
  }
  if (item.requestId !== null && seesRequests.value) {
    actions.push({ key: "request", label: "Zobacz zgłoszenie", icon: ClipboardList, to: { name: "return-request", params: { requestId: item.requestId } }, testid: `order-return-request-${item.sequence}` });
  }
  const correction = correctionOf(item);
  if (correction !== undefined) {
    actions.push({ key: "correction", label: `Zobacz korektę ${correction.number}`, icon: FileText, to: { name: "invoice", params: { invoiceId: correction.invoiceId } }, testid: `order-return-correction-${item.sequence}` });
  }
  return actions;
}

function select(item: Return, key: string, trigger: HTMLElement): void {
  if (key === "refund") {
    emit("refund", item, trigger);
  } else if (key === "restock") {
    emit("restock", item, trigger);
  }
}
</script>

<template>
  <div
    role="region"
    aria-label="Zwroty zamówienia"
    tabindex="0"
    class="overflow-x-auto"
  >
    <table
      data-testid="order-returns-table"
      class="w-full border border-separator text-sm [&_td]:border [&_td]:border-separator [&_th]:border [&_th]:border-separator"
    >
      <TableHeader class="bg-table-head">
        <TableRow class="hover:bg-transparent">
          <TableHead :class="HEAD">
            Zwrot
          </TableHead>
          <TableHead :class="[HEAD, 'hidden md:table-cell']">
            Sztuki
          </TableHead>
          <TableHead :class="[HEAD, 'text-right']">
            Kwota
          </TableHead>
          <TableHead :class="HEAD">
            Zwrot pieniędzy
          </TableHead>
          <TableHead :class="[HEAD, 'hidden sm:table-cell']">
            Towar
          </TableHead>
          <TableHead :class="[HEAD, 'text-right']">
            Akcje
          </TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        <TableRow
          v-for="item in returns"
          :key="item.returnId"
          data-testid="order-return"
          class="align-top"
        >
          <TableCell class="px-2 py-3 whitespace-normal">
            <span
              data-testid="order-return-title"
              class="block font-semibold text-heading"
            >Zwrot {{ item.sequence }}</span>
            <span
              data-testid="order-return-registered"
              class="block text-xs text-muted-foreground"
            >{{ formatDateTime(item.registeredAt) }}, {{ item.staffUsername }}</span>
            <span
              v-if="item.note"
              data-testid="order-return-note"
              class="mt-1 block text-xs break-words whitespace-pre-line"
            >{{ item.note }}</span>
            <ul class="mt-1 text-xs md:hidden">
              <li
                v-for="line in item.lines"
                :key="line.variantId"
                class="break-words"
              >
                {{ lineName(line.variantId) }}: <span class="tabular-nums">{{ line.quantity }} szt.</span>
              </li>
            </ul>
          </TableCell>
          <TableCell class="hidden px-2 py-3 whitespace-normal md:table-cell">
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
          </TableCell>
          <TableCell
            data-testid="order-return-refund-amount"
            class="px-2 py-3 text-right font-semibold whitespace-nowrap tabular-nums"
          >
            {{ formatMoney(item.refund.amount, item.refund.currency) }}
          </TableCell>
          <TableCell class="px-2 py-3 whitespace-normal">
            <div
              data-testid="order-return-refund-state"
              class="flex flex-col items-start gap-1"
            >
              <template v-if="item.refund.completedAt">
                <Badge variant="success">
                  Wykonany
                </Badge>
                <span class="text-xs text-muted-foreground">{{ formatDateTime(item.refund.completedAt) }}<template v-if="item.refund.completedByUsername">, {{ item.refund.completedByUsername }}</template></span>
              </template>
              <template v-else>
                <Badge
                  v-if="item.refund.overdue"
                  data-testid="order-return-refund-overdue"
                  variant="danger"
                >
                  Po terminie
                </Badge>
                <Badge
                  v-else
                  variant="warning"
                >
                  Do wykonania
                </Badge>
                <span class="text-xs text-muted-foreground">do <span data-testid="order-return-refund-due">{{ formatDateTime(item.refund.dueAt) }}</span></span>
              </template>
              <span
                v-if="item.refund.note"
                data-testid="order-return-refund-note"
                class="text-xs break-words whitespace-pre-line"
              >{{ item.refund.note }}</span>
            </div>
          </TableCell>
          <TableCell class="hidden px-2 py-3 whitespace-normal sm:table-cell">
            <div
              data-testid="order-return-restock"
              class="flex flex-col items-start gap-1"
            >
              <template v-if="item.restock">
                <Badge variant="success">
                  Przyjęty na stan
                </Badge>
                <span class="text-xs text-muted-foreground">{{ formatDateTime(item.restock.restockedAt) }}, {{ item.restock.staffUsername }}</span>
              </template>
              <Badge
                v-else
                variant="neutral"
              >
                Czeka na przyjęcie
              </Badge>
            </div>
          </TableCell>
          <TableCell class="px-2 py-3 text-right">
            <RowActions
              v-if="actionsOf(item).length > 0"
              :name="`zwrot ${item.sequence}`"
              :actions="actionsOf(item)"
              wrap
              @select="(key, trigger) => select(item, key, trigger)"
            />
          </TableCell>
        </TableRow>
      </TableBody>
    </table>
  </div>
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
