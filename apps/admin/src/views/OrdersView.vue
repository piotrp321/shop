<script setup lang="ts">
import { nameOrRemoved, valueOrDash } from "@/lib/personalData";
import { useMediaQuery } from "@vueuse/core";
import { CalendarDays, CreditCard, Eye, PackageOpen, Truck } from "lucide-vue-next";
import { computed, nextTick, ref, useId } from "vue";
import { RouterLink } from "vue-router";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import { canExport } from "@/csv/csvExport";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import DateTimeCell from "@/components/list/DateTimeCell.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { SelectItem } from "@/components/ui/select";
import { ariaSortOf } from "@/composables/listSort";
import { useAuthStore } from "@/stores/auth";
import { type OrderStatus, PAYMENT_OPTIONS, paymentStateLabel, STATUS_OPTIONS, statusLabel } from "@/orders/format";
import OrderQueues from "@/orders/OrderQueues.vue";
import PaymentStateLabel from "@/orders/PaymentState.vue";
import { DELIVERY_OPTIONS_LOADING as DELIVERY_LOADING, useDeliveryOptions } from "@/orders/useDeliveryOptions";
import { useOrderQueues } from "@/orders/useOrderQueues";
import { DAY_PRESETS, type DayPreset, EMPTY_MESSAGE, MAX_SEARCH_LENGTH, type OrderListItem, type PaymentFilter, REFUND_FILTER_OPTIONS, SEARCH_HINT, useOrderList } from "@/orders/useOrderList";
import { formatDateTime, formatMoney } from "@/prices/format";

const list = useOrderList();
const queues = useOrderQueues();
const delivery = useDeliveryOptions();
const auth = useAuthStore();
// The export is for the roles that may have it (the API checks it again); the warehouse sees the list without it.
const mayExport = computed(() => canExport(auth.staff, "orders"));
const { search, query, sort, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

// One layout at a time: a table from 640 px, cards below it (the rows and their test ids are never in the DOM twice).
const tableLayout = useMediaQuery("(min-width: 640px)");

const ALL = "all";

const rangeIds = { from: useId(), to: useId(), error: useId(), hint: useId() };
const statusFilterLabel = computed(() => STATUS_OPTIONS.find((option) => option.value === query.value.status)?.label ?? "Status");

function selectStatus(value: unknown): void {
  const option = STATUS_OPTIONS.find((candidate) => candidate.value === value);
  list.selectStatus(option === undefined ? null : (option.value as OrderStatus));
}

// One select for the payment state and the refunds to do: the API takes one of them, so choosing one drops the other.
// „Zwroty do wykonania” is the payment state `refund_pending` with the columns of the refund, so the state is not offered twice.
const PAYMENT_FILTERS: { label: string; value: PaymentFilter }[] = [...PAYMENT_OPTIONS.filter((option) => option.value !== "refund_pending"), ...REFUND_FILTER_OPTIONS];
const paymentFilterLabel = computed(() => PAYMENT_FILTERS.find((option) => option.value === list.paymentFilter.value)?.label ?? "Płatność");
const deliveryFilterLabel = computed(() => (query.value.deliveryMethodId === null ? "Dostawa" : (delivery.nameOf(query.value.deliveryMethodId) ?? "Wybrana metoda")));
const dayFilterLabel = computed(() => {
  const preset = list.dayPreset.value;
  return preset === "all" ? "Data" : preset === "custom" ? "Własny zakres" : (DAY_PRESETS.find((option) => option.value === preset)?.label ?? "Data");
});
// A method the address names but the list of methods does not have (or has not yet) still has to be an option of the select.
const deliveryOptions = computed(() => {
  const id = query.value.deliveryMethodId;
  return id !== null && delivery.nameOf(id) === null ? [...delivery.items.value, { id, name: "Wybrana metoda", active: true }] : delivery.items.value;
});
const deliveryHintId = useId();

function selectPayment(value: unknown): void {
  list.selectPayment(PAYMENT_FILTERS.find((candidate) => candidate.value === value)?.value ?? null);
}

function selectDelivery(value: unknown): void {
  list.selectDelivery(value === ALL ? null : String(value));
}

function selectDayPreset(value: unknown): void {
  const known: DayPreset[] = ["all", "custom", ...DAY_PRESETS.map((option) => option.value)];
  list.selectDayPreset(known.find((preset) => preset === value) ?? "all");
}

const refundPending = computed(() => query.value.refund !== null);
const title = computed(() => (refundPending.value ? "Zwroty do wykonania" : "Zamówienia"));
const crumbs = computed(() => (refundPending.value ? [{ label: "Zamówienia", to: { name: "orders" } }, { label: "Zwroty do wykonania" }] : [{ label: "Zamówienia" }]));

const dateOf = (order: OrderListItem) => formatDateTime(order.placedAt);
const refundAmountOf = (order: OrderListItem) => (order.refund ? formatMoney(order.refund.amount, order.currency) : "—");
const refundDueOf = (order: OrderListItem) => (order.refund ? formatDateTime(order.refund.dueAt) : "—");

const paymentOf = (order: OrderListItem) => paymentStateLabel(order.paymentState).label;
const deliveryOf = (order: OrderListItem) => (order.deliveryMethodName ?? "—") + (order.pickup ? " (punkt odbioru)" : "");

const columns = computed<ListColumn<OrderListItem>[]>(() => [
  { key: "number", header: "Numer", main: true },
  { key: "placedAt", header: "Data", hideBelow: "lg", text: dateOf, sort: ariaSortOf(sort.value, "placedAt") },
  { key: "customer", header: "Klient" },
  { key: "items", header: "Pozycje", hideBelow: "lg", align: "right", text: (order) => String(order.itemCount) },
  { key: "total", header: "Kwota", align: "right", sort: ariaSortOf(sort.value, "total") },
  { key: "payment", header: "Płatność", hideBelow: "lg", text: paymentOf },
  { key: "status", header: "Status" },
  { key: "delivery", header: "Dostawa", hideBelow: "xl", text: deliveryOf },
  ...(refundPending.value
    ? [
        { key: "refundAmount", header: "Kwota zwrotu", align: "right" as const },
        // The refunds to do come in the order of this date (the API's own, no `sort` is sent): the earliest first.
        { key: "refundDue", header: "Termin zwrotu", sort: "ascending" as const },
      ]
    : []),
  { key: "actions", header: "Akcje", align: "right" },
]);

const actionsOf = (order: OrderListItem): RowAction[] => [{ key: "view", label: "Zobacz", icon: Eye, to: { name: "order-detail", params: { orderId: order.orderId } } }];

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
      :title="title"
      :crumbs="crumbs"
    />

    <OrderQueues :queues="queues" />

    <Card class="gap-0 py-0">
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        search-label="Szukaj po numerze zamówienia lub e-mailu"
        search-placeholder="Nr zamówienia, e-mail lub nazwisko"
        :search-max="MAX_SEARCH_LENGTH"
        :search-hint="list.searchHint.value"
        :search-rule="SEARCH_HINT"
        :filtered="filtered"
        :per-page="query.perPage"
        :sort-options="list.sortOptions.value"
        :sort="sort"
        sort-placeholder="Termin zwrotu"
        @update:per-page="list.setPerPage"
        @update:sort="list.setSort"
        @submit="list.submitSearch"
        @clear="clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Status"
            :icon="Truck"
            :empty-value="ALL"
            :model-value="query.status ?? ALL"
            :value-text="statusFilterLabel"
            testid="status-filter"
            class="md:w-44"
            @update:model-value="selectStatus"
          >
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="option in STATUS_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <ListSelect
            label="Płatność"
            :icon="CreditCard"
            :empty-value="ALL"
            :model-value="list.paymentFilter.value ?? ALL"
            :value-text="paymentFilterLabel"
            testid="payment-filter"
            class="md:w-52"
            @update:model-value="selectPayment"
          >
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="option in PAYMENT_FILTERS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <div class="flex min-w-0 flex-col gap-1.5">
            <ListSelect
              label="Dostawa"
              :icon="PackageOpen"
              :empty-value="ALL"
              :model-value="query.deliveryMethodId ?? ALL"
              :value-text="deliveryFilterLabel"
              testid="delivery-filter"
              class="md:w-48"
              :disabled="delivery.loading.value || delivery.error.value !== null"
              :described-by="delivery.loading.value || delivery.error.value !== null ? deliveryHintId : undefined"
              @update:model-value="selectDelivery"
            >
              <SelectItem :value="ALL">
                Wszystkie
              </SelectItem>
              <SelectItem
                v-for="method in deliveryOptions"
                :key="method.id"
                :value="method.id"
              >
                {{ method.name }}{{ method.active ? "" : " (wyłączona)" }}
              </SelectItem>
            </ListSelect>
            <p
              :id="deliveryHintId"
              role="status"
              data-testid="delivery-hint"
              class="max-w-48 text-xs text-muted-foreground empty:hidden"
            >
              {{ delivery.loading.value ? DELIVERY_LOADING : delivery.error.value }}
            </p>
          </div>
          <div class="flex min-w-0 flex-col gap-1.5">
            <ListSelect
              label="Data"
              :icon="CalendarDays"
              empty-value="all"
              :model-value="list.dayPreset.value"
              :value-text="dayFilterLabel"
              testid="day-filter"
              class="md:w-48"
              :disabled="list.rangeDisabled.value"
              :described-by="list.rangeDisabledReason.value === null ? undefined : rangeIds.hint"
              @update:model-value="selectDayPreset"
            >
              <SelectItem value="all">
                Wszystkie
              </SelectItem>
              <SelectItem
                v-for="option in DAY_PRESETS"
                :key="option.value"
                :value="option.value"
              >
                {{ option.label }}
              </SelectItem>
              <SelectItem value="custom">
                Własny zakres
              </SelectItem>
            </ListSelect>
            <p
              :id="rangeIds.hint"
              role="status"
              data-testid="range-hint"
              class="max-w-48 text-xs text-muted-foreground empty:hidden"
            >
              {{ list.rangeDisabledReason.value }}
            </p>
          </div>
          <fieldset
            v-if="list.dayPreset.value === 'custom' && !list.rangeDisabled.value"
            data-testid="custom-range"
            class="flex min-w-0 flex-col gap-1.5"
          >
            <legend class="sr-only">
              Własny zakres dat zamówienia
            </legend>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <div class="flex items-center gap-2">
                <Label :for="rangeIds.from">
                  Od
                </Label>
                <Input
                  :id="rangeIds.from"
                  type="date"
                  data-testid="placed-from"
                  class="w-40"
                  :model-value="list.placedFromField.value"
                  :min="list.dayBounds.value.fromMin"
                  :max="list.dayBounds.value.fromMax"
                  @update:model-value="list.setPlacedFrom(String($event ?? ''))"
                />
              </div>
              <div class="flex items-center gap-2">
                <Label :for="rangeIds.to">
                  Do
                </Label>
                <Input
                  :id="rangeIds.to"
                  type="date"
                  data-testid="placed-to"
                  class="w-40"
                  :model-value="list.placedToField.value"
                  :min="list.dayBounds.value.toMin"
                  :max="list.dayBounds.value.toMax"
                  :aria-invalid="list.rangeError.value === null ? undefined : 'true'"
                  :aria-describedby="list.rangeError.value === null ? undefined : rangeIds.error"
                  @update:model-value="list.setPlacedTo(String($event ?? ''))"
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
        <template #actions>
          <CsvExportButton
            v-if="mayExport && !forbidden"
            type="orders"
            :filters="list.exportFilters"
          />
        </template>
      </ListToolbar>

      <DataTable
        label="Zamówienia"
        :cards="!tableLayout"
        :columns="columns"
        :rows="items"
        :row-key="(order: OrderListItem) => order.orderId"
        row-testid="order-row"
        error-testid="orders-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-number="{ row }">
          <RouterLink
            data-testid="number"
            class="rounded-sm font-bold whitespace-nowrap text-heading hover:underline"
            :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
          >
            {{ row.number }}
          </RouterLink>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.number"
            :actions="actionsOf(row)"
          />
        </template>
        <template #cell-placedAt="{ row }">
          <DateTimeCell
            testid="placed-at"
            :moment="row.placedAt"
          />
        </template>
        <template #cell-customer="{ row }">
          <span
            data-testid="full-name"
            class="block min-w-0 whitespace-normal wrap-anywhere"
          >{{ nameOrRemoved(row.fullName) }}</span>
          <span
            data-testid="email"
            :title="row.email"
            class="block max-w-64 truncate text-xs text-muted-foreground"
          >{{ valueOrDash(row.email) }}</span>
        </template>
        <template #cell-items="{ row }">
          <span
            data-testid="items"
            class="tabular-nums"
          >{{ row.itemCount }}</span>
        </template>
        <template #cell-total="{ row }">
          <span
            data-testid="total"
            class="whitespace-nowrap tabular-nums"
          >{{ formatMoney(row.totalGross, row.currency) }}</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="status"
            :variant="statusLabel(row.status).variant"
          >
            {{ statusLabel(row.status).label }}
          </Badge>
        </template>
        <template #cell-payment="{ row }">
          <span data-testid="payment">
            <PaymentStateLabel :state="row.paymentState" />
          </span>
        </template>
        <template #cell-delivery="{ row }">
          <span
            data-testid="delivery"
            class="block min-w-0 whitespace-normal wrap-anywhere"
          >{{ row.deliveryMethodName ?? "—" }}<span
            v-if="row.pickup"
            data-testid="pickup"
            class="block text-xs text-muted-foreground"
          >punkt odbioru</span></span>
        </template>
        <template #cell-refundAmount="{ row }">
          <span
            data-testid="refund-amount"
            class="whitespace-nowrap tabular-nums"
          >{{ refundAmountOf(row) }}</span>
        </template>
        <template #cell-refundDue="{ row }">
          <div class="flex flex-wrap items-center gap-2">
            <DateTimeCell
              v-if="row.refund"
              testid="refund-due"
              :moment="row.refund.dueAt"
            />
            <span
              v-else
              data-testid="refund-due"
            >—</span>
            <Badge
              v-if="row.refund?.overdue"
              data-testid="refund-overdue"
              variant="danger"
            >
              Po terminie
            </Badge>
          </div>
        </template>

        <template #card="{ row }">
          <div class="flex flex-col gap-2">
            <div class="flex items-start justify-between gap-3">
              <RouterLink
                data-testid="number"
                class="rounded-sm font-bold whitespace-nowrap text-heading hover:underline"
                :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
              >
                {{ row.number }}
              </RouterLink>
              <Badge
                data-testid="status"
                :variant="statusLabel(row.status).variant"
              >
                {{ statusLabel(row.status).label }}
              </Badge>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm">
              <span data-testid="payment"><PaymentStateLabel :state="row.paymentState" /></span>
              <span
                data-testid="delivery"
                class="text-xs text-muted-foreground"
              >{{ deliveryOf(row) }}</span>
            </div>
            <div class="min-w-0 text-sm">
              <span
                data-testid="full-name"
                class="block min-w-0 whitespace-normal wrap-anywhere"
              >{{ nameOrRemoved(row.fullName) }}</span>
              <span
                data-testid="email"
                class="block text-xs break-all text-muted-foreground"
              >{{ valueOrDash(row.email) }}</span>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
              <span
                data-testid="total"
                class="font-bold whitespace-nowrap tabular-nums"
              >{{ formatMoney(row.totalGross, row.currency) }}</span>
              <span class="text-xs text-muted-foreground">Pozycje: <span
                data-testid="items"
                class="tabular-nums"
              >{{ row.itemCount }}</span></span>
              <span
                data-testid="placed-at"
                class="text-xs text-muted-foreground"
              >{{ dateOf(row) }}</span>
            </div>
            <div
              v-if="refundPending && row.refund"
              class="flex flex-col gap-1 border-t border-separator pt-2 text-sm"
            >
              <span>Kwota zwrotu: <span
                data-testid="refund-amount"
                class="font-bold whitespace-nowrap tabular-nums"
              >{{ refundAmountOf(row) }}</span></span>
              <span class="flex flex-wrap items-center gap-2">Termin zwrotu: <span data-testid="refund-due">{{ refundDueOf(row) }}</span>
                <Badge
                  v-if="row.refund.overdue"
                  data-testid="refund-overdue"
                  variant="danger"
                >
                  Po terminie
                </Badge></span>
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
