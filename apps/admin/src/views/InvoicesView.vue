<script setup lang="ts">
import { useMediaQuery } from "@vueuse/core";
import { computed, nextTick, ref, useId } from "vue";
import { RouterLink } from "vue-router";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { ariaSortOf } from "@/composables/listSort";
import { documentKindLabel, KIND_OPTIONS, KSEF_STATUS_OPTIONS, ksefStatusLabel } from "@/invoices/format";
import { EMPTY_MESSAGE, type InvoiceListItem, MAX_SEARCH_LENGTH, SEARCH_HINT, useInvoiceList } from "@/invoices/useInvoiceList";
import { nameOrRemoved } from "@/lib/personalData";
import { formatDateTime, formatMoney } from "@/prices/format";

const list = useInvoiceList();
const { search, query, sort, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

// One layout at a time: a table from 640 px, cards below it (the rows and their test ids are never in the DOM twice).
const tableLayout = useMediaQuery("(min-width: 640px)");

const ALL = "all";
const kindFilterId = useId();
const ksefFilterId = useId();
const rangeIds = { from: useId(), to: useId(), error: useId() };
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
  { key: "order", header: "Zamówienie", hideBelow: "md" },
  { key: "buyer", header: "Nabywca" },
  { key: "total", header: "Kwota", align: "right", sort: ariaSortOf(sort.value, "total") },
  { key: "ksef", header: "KSeF" },
]);

const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);

// „Wyczyść filtry” goes away with the filters, so the focus goes to the search field.
async function clearFilters() {
  list.clearFilters();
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

    <Card class="gap-0 py-0">
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        search-label="Szukaj faktury po numerze dokumentu, numerze zamówienia lub NIP"
        search-placeholder="Numer dokumentu, zamówienia lub NIP"
        :search-max="MAX_SEARCH_LENGTH"
        :search-hint="SEARCH_HINT"
        :filtered="filtered"
        :per-page="query.perPage"
        :sort-options="list.sortOptions.value"
        :sort="sort"
        @update:per-page="list.setPerPage"
        @update:sort="list.setSort"
        @submit="list.submitSearch"
        @clear="clearFilters"
      >
        <template #filters>
          <div class="flex flex-col gap-1.5">
            <Label :for="kindFilterId">
              Typ
            </Label>
            <Select
              :model-value="query.kind ?? ALL"
              @update:model-value="selectKind"
            >
              <SelectTrigger
                :id="kindFilterId"
                data-testid="kind-filter"
                class="w-40"
              >
                <SelectValue>{{ kindFilterLabel }}</SelectValue>
              </SelectTrigger>
              <SelectContent>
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
              </SelectContent>
            </Select>
          </div>
          <div class="flex flex-col gap-1.5">
            <Label :for="ksefFilterId">
              Status KSeF
            </Label>
            <Select
              :model-value="query.ksefStatus ?? ALL"
              @update:model-value="selectKsefStatus"
            >
              <SelectTrigger
                :id="ksefFilterId"
                data-testid="ksef-filter"
                class="w-44"
              >
                <SelectValue>{{ ksefFilterLabel }}</SelectValue>
              </SelectTrigger>
              <SelectContent>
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
              </SelectContent>
            </Select>
          </div>
          <fieldset class="flex min-w-0 flex-col gap-1.5">
            <legend class="mb-1.5 text-sm leading-none font-medium">
              Data wystawienia
            </legend>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <div class="flex items-center gap-2">
                <Label :for="rangeIds.from">
                  Od
                </Label>
                <Input
                  :id="rangeIds.from"
                  type="date"
                  data-testid="issued-from"
                  class="w-40"
                  :model-value="list.issuedFromField.value"
                  :min="list.dayBounds.value.fromMin"
                  :max="list.dayBounds.value.fromMax"
                  @update:model-value="list.setIssuedFrom(String($event ?? ''))"
                />
              </div>
              <div class="flex items-center gap-2">
                <Label :for="rangeIds.to">
                  Do
                </Label>
                <Input
                  :id="rangeIds.to"
                  type="date"
                  data-testid="issued-to"
                  class="w-40"
                  :model-value="list.issuedToField.value"
                  :min="list.dayBounds.value.toMin"
                  :max="list.dayBounds.value.toMax"
                  :aria-invalid="list.rangeError.value === null ? undefined : 'true'"
                  :aria-describedby="list.rangeError.value === null ? undefined : rangeIds.error"
                  @update:model-value="list.setIssuedTo(String($event ?? ''))"
                />
              </div>
            </div>
            <p
              v-if="list.rangeError.value !== null"
              :id="rangeIds.error"
              role="alert"
              data-testid="range-error"
              class="max-w-72 text-xs text-destructive"
            >
              {{ list.rangeError.value }}
            </p>
          </fieldset>
        </template>
      </ListToolbar>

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
        </template>
        <template #cell-issuedAt="{ row }">
          <span data-testid="issued-at">{{ issuedOf(row) }}</span>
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
