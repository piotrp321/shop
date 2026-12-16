<script setup lang="ts">
import { watch } from "vue";
import { RouterLink } from "vue-router";
import FormSection from "@/components/FormSection.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { formatDateTime, formatMoney } from "@/prices/format";
import { documentKindLabel, ksefStatusLabel } from "./format";
import { type OrderInvoice, useOrderInvoices } from "./useOrderInvoices";

/** The section „Faktury” of the order details: the documents of the order with links to their cards. */
const props = defineProps<{ orderId: string; version: number | null }>();

const emit = defineEmits<{ documents: [documents: OrderInvoice[] | null] }>();

const { invoices, loading, error, forbidden, retry } = useOrderInvoices(
  () => props.orderId,
  () => props.version,
);
// The section „Zwroty” links each return to its correction from the same read.
watch(invoices, (documents) => emit("documents", documents), { immediate: true });

</script>

<template>
  <FormSection
    title="Faktury"
    data-testid="order-invoices"
  >
    <template
      v-if="!error && invoices !== null && invoices.length === 0"
      #actions
    >
      <Button
        type="button"
        variant="outline"
        size="sm"
        data-testid="order-invoices-refresh"
        :aria-disabled="loading"
        @click="loading || retry()"
      >
        Odśwież
      </Button>
    </template>
    <Skeleton
      v-if="invoices === null && loading"
      data-testid="order-invoices-loading"
      class="h-16 w-full"
    />
    <Alert
      v-else-if="error"
      data-testid="order-invoices-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          v-if="!forbidden"
          type="button"
          variant="outline"
          size="sm"
          data-testid="order-invoices-retry"
          @click="retry()"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>
    <!-- The invoice is issued by a worker a moment after the shipment, so the empty state can be read again. -->
    <div
      v-else-if="invoices !== null && invoices.length === 0"
      data-testid="order-invoices-empty"
      class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-muted-foreground"
    >
      <span>Zamówienie nie ma jeszcze dokumentów.</span>
    </div>
    <ul
      v-else-if="invoices !== null"
      class="flex flex-col divide-y divide-separator"
    >
      <li
        v-for="document in invoices"
        :key="document.invoiceId"
        data-testid="order-invoice"
        class="flex flex-col gap-1 py-3 text-sm first:pt-0 last:pb-0"
      >
        <span class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
          <RouterLink
            data-testid="order-invoice-link"
            class="rounded-sm font-semibold break-all text-interface underline underline-offset-4"
            :to="{ name: 'invoice', params: { invoiceId: document.invoiceId } }"
          >{{ document.number }}</RouterLink>
          <Badge :variant="ksefStatusLabel(document.ksefStatus).variant">
            KSeF: {{ ksefStatusLabel(document.ksefStatus).label }}
          </Badge>
        </span>
        <span class="flex flex-wrap justify-between gap-x-3 text-xs text-muted-foreground">
          <span>{{ documentKindLabel(document.kind, document.correctionKind) }}, {{ formatDateTime(document.issuedAt) }}</span>
          <span class="tabular-nums">{{ formatMoney(document.totalGross, document.currency) }}</span>
        </span>
      </li>
    </ul>
  </FormSection>
</template>
