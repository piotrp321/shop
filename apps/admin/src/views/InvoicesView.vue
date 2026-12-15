<script setup lang="ts">
import { useMediaQuery } from "@vueuse/core";
import { Download, Eye, FileText, X } from "lucide-vue-next";
import { computed, nextTick, ref, watch } from "vue";
import { RouterLink } from "vue-router";
import { canViewCustomers } from "@/auth/permissions";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import DateTimeCell from "@/components/list/DateTimeCell.vue";
import DayRangeFilter from "@/components/list/DayRangeFilter.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { SelectItem } from "@/components/ui/select";
import { ariaSortOf } from "@/composables/listSort";
import { saveFile } from "@/csv/csvExport";
import { documentKindLabel, KIND_OPTIONS, KSEF_STATUS_OPTIONS, ksefStatusLabel } from "@/invoices/format";
import { STATUS_TEXT } from "@/orders/format";
import { readInvoiceFile } from "@/invoices/useInvoiceDetail";
import { EMPTY_MESSAGE, type InvoiceListItem, MAX_SEARCH_LENGTH, SEARCH_HINT, useInvoiceList } from "@/invoices/useInvoiceList";
import { nameOrRemoved } from "@/lib/personalData";
import { formatDateTime, formatMoney } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";

const list = useInvoiceList();
const auth = useAuthStore();
// The link to the card of the customer is for the roles that open it (the route checks it again).
const mayViewCustomers = computed(() => canViewCustomers(auth.staff));
const { search, query, sort, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

// One layout at a time: a table from 640 px, cards below it (the rows and their test ids are never in the DOM twice).
const tableLayout = useMediaQuery("(min-width: 640px)");

const ALL = "all";
const kindFilterLabel = computed(() => KIND_OPTIONS.find((option) => option.value === query.value.kind)?.label ?? "Wszystkie");
const ksefFilterLabel = computed(() => KSEF_STATUS_OPTIONS.find((option) => option.value === query.value.ksefStatus)?.label ?? "Wszystkie");

function selectKind(value: unknown): void {
  list.selectKind(KIND_OPTIONS.find((option) => option.value === value)?.value ?? null);
}

function selectKsefStatus(value: unknown): void {
  list.selectKsefStatus(KSEF_STATUS_OPTIONS.find((option) => option.value === value)?.value ?? null);
}

const issuedOf = (invoice: InvoiceListItem) => formatDateTime(invoice.issuedAt);
const buyerOf = (invoice: InvoiceListItem) => nameOrRemoved(invoice.personalDataRemoved ? "" : invoice.buyerName);

const columns = computed<ListColumn<InvoiceListItem>[]>(() => [
  { key: "number", header: "Numer", main: true },
  { key: "issuedAt", header: "Data wystawienia", hideBelow: "lg", text: issuedOf, sort: ariaSortOf(sort.value, "issuedAt") },
  { key: "buyer", header: "Nabywca" },
  { key: "order", header: "Zamówienie", hideBelow: "md" },
  { key: "total", header: "Kwota", align: "right", sort: ariaSortOf(sort.value, "total") },
  { key: "ksef", header: "KSeF" },
  { key: "actions", header: "Akcje", align: "right" },
]);

const actionsOf = (invoice: InvoiceListItem): RowAction[] => [
  { key: "view", label: "Zobacz", icon: Eye, to: { name: "invoice", params: { invoiceId: invoice.invoiceId } } },
  { key: "pdf", label: "Pobierz PDF", icon: Download },
];

// The PDF of a row: one read at a time; a refusal is said above the table (aria-live).
const downloading = ref(false);
const fileError = ref<string | null>(null);
// The refusal belongs to a row of the page shown: another page, filter or search drops it.
watch(items, () => {
  fileError.value = null;
});

async function rowAction(key: string, invoice: InvoiceListItem): Promise<void> {
  if (key !== "pdf" || downloading.value) {
    return;
  }
  downloading.value = true;
  fileError.value = null;
  const result = await readInvoiceFile(invoice.invoiceId, invoice.number, "pdf");
  downloading.value = false;
  if ("error" in result) {
    fileError.value = result.error;
    return;
  }
  saveFile(result.file, result.fileName);
}

const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);

// „Wyczyść filtry” and the marker of the customer go away with the filters, so the focus goes to the search field.
async function clearFilters() {
  list.clearFilters();
  await nextTick();
  toolbar.value?.focusSearch();
}

async function clearCustomer() {
  list.clearCustomer();
  await nextTick();
  toolbar.value?.focusSearch();
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Faktury"
      :crumbs="[{ label: 'Zamówienia', to: { name: 'orders' } }, { label: 'Faktury' }]"
    />

    <!-- The documents of one customer (from the card of the customer): the marker says so and drops the filter. -->
    <div
      v-if="query.customerId !== null"
      data-testid="customer-marker"
      class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-lg bg-card px-5 py-3 text-sm"
    >
      <span class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <span class="font-semibold text-heading">Faktury klienta</span>
        <RouterLink
          v-if="mayViewCustomers"
          data-testid="customer-marker-link"
          class="rounded-sm text-interface underline underline-offset-4"
          :to="{ name: 'customer', params: { customerId: query.customerId } }"
        >
          Karta klienta
        </RouterLink>
      </span>
      <Button
        type="button"
        variant="outline"
        size="sm"
        data-testid="customer-marker-clear"
        @click="clearCustomer"
      >
        <X aria-hidden="true" />
        Pokaż faktury wszystkich klientów
      </Button>
    </div>

    <Card class="gap-0 py-0">
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        search-label="Szukaj faktury po numerze dokumentu, numerze zamówienia lub NIP"
        search-placeholder="Numer dokumentu, zamówienia lub NIP"
        :search-max="MAX_SEARCH_LENGTH"
        :search-rule="SEARCH_HINT"
        :filtered="filtered"
        :filter-count="list.filterCount.value"
        :per-page="query.perPage"
        :sort-options="list.sortOptions.value"
        :sort="sort"
        @update:per-page="list.setPerPage"
        @update:sort="list.setSort"
        @submit="list.submitSearch"
        @clear="clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Typ"
            :model-value="query.kind ?? ALL"
            :value-text="kindFilterLabel"
            testid="kind-filter"
            class="md:w-52"
            @update:model-value="selectKind"
          >
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="option in KIND_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <ListSelect
            label="Status KSeF"
            :model-value="query.ksefStatus ?? ALL"
            :value-text="ksefFilterLabel"
            testid="ksef-filter"
            class="md:w-52"
            @update:model-value="selectKsefStatus"
          >
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="option in KSEF_STATUS_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <DayRangeFilter
            :preset="list.dayPreset.value"
            :from="list.issuedFromField.value"
            :to="list.issuedToField.value"
            :bounds="list.dayBounds.value"
            :error="list.rangeError.value"
            legend="Własny zakres dat wystawienia"
            @update:preset="list.selectDayPreset"
            @update:from="list.setIssuedFrom"
            @update:to="list.setIssuedTo"
          />
        </template>
      </ListToolbar>

      <!-- Always in the page, so that the refusal is read when it appears; without one it takes no space. -->
      <p
        aria-live="polite"
        data-testid="file-error"
        class="px-4 text-sm text-status-danger"
        :class="fileError === null ? 'sr-only' : 'pt-3'"
      >
        {{ fileError ?? "" }}
      </p>

      <DataTable
        label="Faktury"
        :cards="!tableLayout"
        :columns="columns"
        :rows="items"
        :row-key="(invoice: InvoiceListItem) => invoice.invoiceId"
        row-testid="invoice-row"
        error-testid="invoices-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-number="{ row }">
          <div class="flex items-center gap-2.5">
            <FileText
              :class="['size-5 shrink-0', STATUS_TEXT[ksefStatusLabel(row.ksefStatus).variant]]"
              aria-hidden="true"
            />
            <div class="min-w-0">
              <RouterLink
                data-testid="invoice-number"
                class="block rounded-sm font-bold whitespace-nowrap text-heading hover:underline"
                :to="{ name: 'invoice', params: { invoiceId: row.invoiceId } }"
              >
                {{ row.number }}
              </RouterLink>
              <span
                data-testid="invoice-kind"
                class="block text-xs text-muted-foreground"
              >{{ documentKindLabel(row.kind, row.correctionKind) }}</span>
            </div>
          </div>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.number"
            :actions="actionsOf(row)"
            @select="(key) => rowAction(key, row)"
          />
        </template>
        <template #cell-issuedAt="{ row }">
          <DateTimeCell
            testid="issued-at"
            :moment="row.issuedAt"
          />
        </template>
        <template #cell-order="{ row }">
          <RouterLink
            data-testid="invoice-order"
            class="rounded-sm whitespace-nowrap text-interface underline underline-offset-4"
            :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
          >
            {{ row.orderNumber }}
          </RouterLink>
        </template>
        <template #cell-buyer="{ row }">
          <span
            data-testid="buyer-name"
            class="block max-w-64 truncate"
            :title="buyerOf(row)"
          >{{ buyerOf(row) }}</span>
          <span
            v-if="row.buyerNip"
            data-testid="buyer-nip"
            class="block text-xs text-muted-foreground tabular-nums"
          >NIP {{ row.buyerNip }}</span>
        </template>
        <template #cell-total="{ row }">
          <span
            data-testid="total-gross"
            class="whitespace-nowrap tabular-nums"
          >{{ formatMoney(row.totalGross, row.currency) }}</span>
        </template>
        <template #cell-ksef="{ row }">
          <Badge
            data-testid="ksef-status"
            :variant="ksefStatusLabel(row.ksefStatus).variant"
          >
            {{ ksefStatusLabel(row.ksefStatus).label }}
          </Badge>
        </template>

        <template #card="{ row }">
          <div class="flex flex-col gap-2">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
              <RouterLink
                data-testid="invoice-number"
                class="rounded-sm font-bold break-all text-heading hover:underline"
                :to="{ name: 'invoice', params: { invoiceId: row.invoiceId } }"
              >
                {{ row.number }}
              </RouterLink>
              <Badge
                data-testid="ksef-status"
                :variant="ksefStatusLabel(row.ksefStatus).variant"
              >
                {{ ksefStatusLabel(row.ksefStatus).label }}
              </Badge>
            </div>
            <span
              data-testid="invoice-kind"
              class="text-xs text-muted-foreground"
            >{{ documentKindLabel(row.kind, row.correctionKind) }}</span>
            <span
              data-testid="buyer-name"
              class="break-words"
            >{{ buyerOf(row) }}<template v-if="row.buyerNip">, NIP {{ row.buyerNip }}</template></span>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
              <span
                data-testid="total-gross"
                class="font-bold whitespace-nowrap tabular-nums"
              >{{ formatMoney(row.totalGross, row.currency) }}</span>
              <RouterLink
                data-testid="invoice-order"
                class="rounded-sm text-xs text-interface underline underline-offset-4"
                :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
              >
                {{ row.orderNumber }}
              </RouterLink>
              <span
                data-testid="issued-at"
                class="text-xs text-muted-foreground"
              >{{ issuedOf(row) }}</span>
            </div>
          </div>
        </template>

        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            :empty-text="EMPTY_MESSAGE"
            @clear="clearFilters"
          />
        </template>
      </DataTable>

      <div
        v-if="loaded && (items.length > 0 || hasPrevious)"
        class="border-t border-separator px-4 py-3"
      >
        <ListPager
          :has-previous="hasPrevious"
          :has-next="hasNext"
          :page-number="pageNumber"
          :range="range"
          :total="total"
          @previous="list.goPrevious"
          @next="list.goNext"
        />
      </div>
    </Card>
  </div>
</template>
