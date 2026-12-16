<script setup lang="ts">
import { RouterLink } from "vue-router";
import FormSection from "@/components/FormSection.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { formatDateTime, formatMoney } from "@/prices/format";
import { documentKindLabel, ksefStatusLabel } from "./format";
import { useCustomerInvoices } from "./useCustomerInvoices";

/** The section „Faktury” of the card of a customer: the newest documents with a link to the list of all of them. */
const props = defineProps<{ customerId: string }>();

const { invoices, loading, error, forbidden, retry } = useCustomerInvoices(() => props.customerId);
</script>

<template>
  <FormSection
    title="Faktury"
    data-testid="customer-invoices"
  >
    <Skeleton
      v-if="invoices === null && loading"
      data-testid="customer-invoices-loading"
      class="h-16 w-full"
    />
    <Alert
      v-else-if="error"
      data-testid="customer-invoices-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          v-if="!forbidden"
          type="button"
          variant="outline"
          size="sm"
          data-testid="customer-invoices-retry"
          @click="retry()"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>
    <p
      v-else-if="invoices !== null && invoices.length === 0"
      data-testid="customer-invoices-empty"
      class="text-sm text-muted-foreground"
    >
      Klient nie ma jeszcze faktur.
    </p>
    <template v-else-if="invoices !== null">
      <ul class="flex flex-col divide-y divide-separator">
        <li
          v-for="document in invoices"
          :key="document.invoiceId"
          data-testid="customer-invoice"
          class="flex flex-col gap-1 py-3 text-sm first:pt-0 last:pb-0"
        >
          <span class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
            <RouterLink
              data-testid="customer-invoice-link"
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
      <RouterLink
        data-testid="customer-invoices-all"
        class="self-start rounded-sm text-sm text-interface underline underline-offset-4"
        :to="{ name: 'invoices', query: { customerId } }"
      >
        Wszystkie faktury klienta
      </RouterLink>
    </template>
  </FormSection>
</template>
