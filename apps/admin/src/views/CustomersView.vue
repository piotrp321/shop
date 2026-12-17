<script setup lang="ts">
import { nameOrRemoved, valueOrDash } from "@/lib/personalData";
import { useMediaQuery } from "@vueuse/core";
import { Eye } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import DateTimeCell from "@/components/list/DateTimeCell.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Card } from "@/components/ui/card";
import { ariaSortOf } from "@/composables/listSort";
import CustomerAvatar from "@/customers/CustomerAvatar.vue";
import { type CustomerListItem, EMPTY_MESSAGE, MAX_SEARCH_LENGTH, SEARCH_HINT, useCustomerList } from "@/customers/useCustomerList";
import { formatDateTime, formatMoney } from "@/prices/format";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import { canExport } from "@/csv/csvExport";
import { useAuthStore } from "@/stores/auth";

const auth = useAuthStore();
const list = useCustomerList();
const { search, query, sort, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

// One layout at a time: a table from 640 px, cards below it (the rows and their test ids are never in the DOM twice).
const tableLayout = useMediaQuery("(min-width: 640px)");

const lastOrderOf = (customer: CustomerListItem) => formatDateTime(customer.lastOrderAt);
const firstOrderOf = (customer: CustomerListItem) => formatDateTime(customer.firstOrderAt);

// As the customers of Paces (apps-ecommerce-customers): the avatar with the name, the e-mail, the phone, the first and
// the last order, the orders, the money paid and the actions. „Wpłacono” is what the paid orders brought, the refunds not
// taken off (the card of the customer shows them).
const columns = computed<ListColumn<CustomerListItem>[]>(() => [
  { key: "customer", header: "Klient", main: true, sort: ariaSortOf(sort.value, "name") },
  { key: "email", header: "E-mail", hideBelow: "md", text: (customer) => valueOrDash(customer.email) },
  { key: "phone", header: "Telefon", hideBelow: "lg", text: (customer) => valueOrDash(customer.phone) },
  { key: "firstOrderAt", header: "Pierwsze zamówienie", hideBelow: "lg", text: firstOrderOf },
  { key: "lastOrderAt", header: "Ostatnie zamówienie", hideBelow: "md", text: lastOrderOf, sort: ariaSortOf(sort.value, "lastOrderAt") },
  { key: "orders", header: "Zamówienia", align: "right", sort: ariaSortOf(sort.value, "orderCount") },
  { key: "paidGross", header: "Wpłacono", align: "right", sort: ariaSortOf(sort.value, "paidGross") },
  { key: "actions", header: "Akcje", align: "right" },
]);

const actionsOf = (customer: CustomerListItem): RowAction[] => [
  { key: "view", label: "Zobacz", icon: Eye, to: { name: "customer", params: { customerId: customer.customerId } } },
];

const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);

// „Wyczyść filtry” goes away with the search, so the focus goes to the search field.
async function clearFilters() {
  list.clearFilters();
  await nextTick();
  toolbar.value?.focusSearch();
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Klienci"
      :crumbs="[{ label: 'Klienci' }]"
    />

    <Card class="gap-0 py-0">
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        search-label="Szukaj klienta po e-mailu lub nazwisku"
        search-placeholder="E-mail lub nazwisko"
        :search-max="MAX_SEARCH_LENGTH"
        :search-hint="list.searchHint.value"
        :search-rule="SEARCH_HINT"
        search-on-enter
        :filtered="filtered"
        :per-page="query.perPage"
        :sort-options="list.sortOptions.value"
        :sort="sort"
        @update:per-page="list.setPerPage"
        @update:sort="list.setSort"
        @submit="list.submitSearch"
        @clear="clearFilters"
      >
        <template #actions>
          <CsvExportButton
            v-if="canExport(auth.staff, 'customers') && !forbidden"
            type="customers"
            :filters="list.exportFilters"
          />
        </template>
      </ListToolbar>

      <DataTable
        label="Klienci"
        :cards="!tableLayout"
        :columns="columns"
        :rows="items"
        :row-key="(customer: CustomerListItem) => customer.customerId"
        row-testid="customer-row"
        error-testid="customers-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-customer="{ row }">
          <div class="flex items-center gap-2.5">
            <CustomerAvatar
              :name="row.fullName"
              :customer-id="row.customerId"
            />
            <RouterLink
              data-testid="full-name"
              class="block min-w-0 rounded-sm font-bold break-words text-heading hover:underline"
              :to="{ name: 'customer', params: { customerId: row.customerId } }"
            >
              {{ nameOrRemoved(row.fullName) }}
            </RouterLink>
          </div>
        </template>
        <template #cell-email="{ row }">
          <span
            data-testid="email"
            :title="row.email"
            class="block max-w-64 truncate"
          >{{ valueOrDash(row.email) }}</span>
        </template>
        <template #cell-phone="{ row }">
          <span
            data-testid="phone"
            class="whitespace-nowrap tabular-nums"
          >{{ valueOrDash(row.phone) }}</span>
        </template>
        <template #cell-firstOrderAt="{ row }">
          <DateTimeCell
            testid="first-order-at"
            :moment="row.firstOrderAt"
          />
        </template>
        <template #cell-lastOrderAt="{ row }">
          <DateTimeCell
            testid="last-order-at"
            :moment="row.lastOrderAt"
          />
        </template>
        <template #cell-orders="{ row }">
          <span
            data-testid="order-count"
            class="tabular-nums"
          >{{ row.orderCount }}</span>
        </template>
        <template #cell-paidGross="{ row }">
          <span
            data-testid="paid-gross"
            class="whitespace-nowrap tabular-nums"
          >{{ formatMoney(row.paidGross, row.currency) }}</span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="nameOrRemoved(row.fullName)"
            :actions="actionsOf(row)"
          />
        </template>

        <!-- Below 640 px a card of a fixed grid: the customer, then the money and the orders, then the last order. -->
        <template #card="{ row }">
          <div class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-2.5 gap-y-2">
            <CustomerAvatar
              :name="row.fullName"
              :customer-id="row.customerId"
            />
            <div class="min-w-0">
              <RouterLink
                data-testid="full-name"
                class="block rounded-sm font-bold break-words text-heading hover:underline"
                :to="{ name: 'customer', params: { customerId: row.customerId } }"
              >
                {{ nameOrRemoved(row.fullName) }}
              </RouterLink>
              <span
                data-testid="email"
                class="block text-xs break-all text-muted-foreground"
              >{{ valueOrDash(row.email) }}</span>
            </div>
            <div class="col-start-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs text-muted-foreground">
              <span>Wpłacono: <span
                data-testid="paid-gross"
                class="font-bold whitespace-nowrap text-foreground tabular-nums"
              >{{ formatMoney(row.paidGross, row.currency) }}</span></span>
              <span class="text-right">Zamówienia: <span
                data-testid="order-count"
                class="font-bold text-foreground tabular-nums"
              >{{ row.orderCount }}</span></span>
              <span class="col-span-2">Ostatnie zamówienie: <span data-testid="last-order-at">{{ lastOrderOf(row) }}</span></span>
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
