<script setup lang="ts">
import { useMediaQuery } from "@vueuse/core";
import { Eye, ImageIcon } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import CustomerFilterMarker from "@/components/list/CustomerFilterMarker.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import DateTimeCell from "@/components/list/DateTimeCell.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { SelectItem } from "@/components/ui/select";
import { canExport } from "@/csv/csvExport";
import OrderQueues from "@/orders/OrderQueues.vue";
import { useOrderQueues } from "@/orders/useOrderQueues";
import { formatDateTime, formatMoney } from "@/prices/format";
import { thumbnailSources } from "@/products/thumbnail";
import { formatDay } from "@/reports/format";
import { KIND_OPTIONS, kindLabel, reasonLabel, requestStatusLabel, STATUS_OPTIONS } from "@/return-requests/format";
import { useAuthStore } from "@/stores/auth";
import {
  EMPTY_MESSAGE,
  EMPTY_SUBMITTED_MESSAGE,
  type KindFilter,
  MAX_SEARCH_LENGTH,
  type ReturnRequestListItem,
  SEARCH_HINT,
  type StatusFilter,
  useReturnRequestList,
} from "@/return-requests/useReturnRequestList";

/**
 * The return and complaint requests of the customers (docs/features/post-sale/spec.md, „Panel”), as the refunds of the
 * Paces template (apps-ecommerce-refunds): the queues over the list, the search by a number, the request with its first
 * product, its customer, the amount refunded, the term to answer a complaint or the day of the decision, and the status.
 */
const auth = useAuthStore();
const list = useReturnRequestList();
const queues = useOrderQueues();
const { search, query, status, kind, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;
const tableLayout = useMediaQuery("(min-width: 640px)");

const ALL = "all";
const statusText = computed(() => STATUS_OPTIONS.find((option) => option.value === status.value)?.label ?? "Wszystkie");
const kindText = computed(() => KIND_OPTIONS.find((option) => option.value === kind.value)?.label ?? "Wszystkie");
const emptyText = computed(() => (status.value === "submitted" && kind.value === "all" && query.value.q === null ? EMPTY_SUBMITTED_MESSAGE : EMPTY_MESSAGE));

function selectStatus(value: unknown): void {
  const option = STATUS_OPTIONS.find((candidate) => candidate.value === value);
  list.setStatus(option === undefined ? (ALL as StatusFilter) : option.value);
}

function selectKind(value: unknown): void {
  const option = KIND_OPTIONS.find((candidate) => candidate.value === value);
  list.setKind(option === undefined ? (ALL as KindFilter) : option.value);
}

const amountOf = (request: ReturnRequestListItem) => (request.refundAmount === null ? "—" : formatMoney(request.refundAmount, request.currency));
const moreLines = (request: ReturnRequestListItem) => (request.lines > 1 ? `+${request.lines - 1}` : null);

const columns: ListColumn<ReturnRequestListItem>[] = [
  { key: "number", header: "Zgłoszenie", main: true },
  { key: "product", header: "Produkt" },
  { key: "customer", header: "Klient", hideBelow: "md" },
  { key: "amount", header: "Kwota zwrotu", align: "right", hideBelow: "lg", text: amountOf },
  { key: "submittedAt", header: "Zgłoszono", hideBelow: "lg", text: (request) => formatDateTime(request.submittedAt) },
  { key: "term", header: "Termin / decyzja" },
  { key: "status", header: "Status" },
  { key: "actions", header: "Akcje", align: "right" },
];

const actionsOf = (request: ReturnRequestListItem): RowAction[] => [{ key: "view", label: "Zobacz", icon: Eye, to: { name: "return-request", params: { requestId: request.id } } }];

const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);

// „Wyczyść filtry” goes away with the filters, so the focus goes to the search field.
async function clearFilters() {
  list.clearFilters();
  await nextTick();
  toolbar.value?.focusSearch();
}

// The marker of the customer goes away with its filter, so the focus goes to the search field.
async function clearCustomer() {
  list.clearCustomer();
  await nextTick();
  toolbar.value?.focusSearch();
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Zgłoszenia"
      :crumbs="[{ label: 'Zamówienia', to: { name: 'orders' } }, { label: 'Zgłoszenia' }]"
    />

    <OrderQueues
      :queues="queues"
      :tiles="['returnRequests', 'overdueComplaints', 'pendingRefunds']"
      label="Kolejki zgłoszeń"
    />

    <CustomerFilterMarker
      v-if="query.customerId !== null"
      :customer-id="query.customerId"
      title="Zgłoszenia klienta"
      clear-label="Pokaż zgłoszenia wszystkich klientów"
      @clear="clearCustomer"
    />

    <Card class="gap-0 py-0">
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        search-label="Szukaj po numerze zgłoszenia lub zamówienia"
        search-placeholder="Nr zgłoszenia lub zamówienia"
        :search-max="MAX_SEARCH_LENGTH"
        :search-rule="SEARCH_HINT"
        search-on-enter
        :filtered="filtered"
        :filter-count="list.filterCount.value"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
        @submit="list.submitSearch"
        @clear="clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Status"
            :model-value="status"
            :value-text="statusText"
            testid="status-filter"
            class="md:w-44"
            @update:model-value="selectStatus"
          >
            <SelectItem
              v-for="option in STATUS_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
          </ListSelect>
          <ListSelect
            label="Rodzaj"
            :model-value="kind"
            :value-text="kindText"
            testid="kind-filter"
            class="md:w-44"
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
        </template>
        <template #actions>
          <CsvExportButton
            v-if="canExport(auth.staff, 'return_requests') && !forbidden"
            type="return_requests"
            :filters="list.exportFilters"
          />
        </template>
      </ListToolbar>

      <DataTable
        label="Lista zgłoszeń"
        :cards="!tableLayout"
        :columns="columns"
        :rows="items"
        :row-key="(request: ReturnRequestListItem) => request.id"
        row-testid="return-request-row"
        error-testid="return-requests-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-number="{ row }">
          <RouterLink
            data-testid="request-link"
            class="rounded-sm font-bold whitespace-nowrap text-heading hover:underline"
            :to="{ name: 'return-request', params: { requestId: row.id } }"
          >
            {{ row.number }}
          </RouterLink>
          <span
            data-testid="request-kind"
            class="block text-xs text-muted-foreground"
          >{{ kindLabel(row.kind) }}</span>
          <span
            v-if="row.reason"
            data-testid="request-reason"
            class="block text-xs text-muted-foreground"
          >{{ reasonLabel(row.reason) }}</span>
        </template>
        <template #cell-product="{ row }">
          <div class="flex min-w-0 items-center gap-3">
            <img
              v-if="row.firstLine.image && thumbnailSources(row.firstLine.image.variants)"
              data-testid="request-image"
              class="size-9 shrink-0 rounded-md object-cover"
              :src="thumbnailSources(row.firstLine.image.variants)!.src"
              :srcset="thumbnailSources(row.firstLine.image.variants)!.srcset"
              sizes="36px"
              width="36"
              height="36"
              :alt="row.firstLine.image.alt"
            >
            <span
              v-else
              data-testid="request-image-placeholder"
              class="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
            >
              <ImageIcon
                class="size-4"
                aria-hidden="true"
              />
            </span>
            <span class="min-w-0">
              <span
                data-testid="request-product"
                class="block max-w-48 truncate text-heading"
                :title="row.firstLine.productName"
              >{{ row.firstLine.productName }}</span>
              <span class="block text-xs text-muted-foreground">
                <span
                  v-if="moreLines(row)"
                  data-testid="request-more-lines"
                >{{ moreLines(row) }} · </span><span
                  data-testid="request-pieces"
                  class="tabular-nums"
                >{{ row.pieces }} szt.</span>
                · <RouterLink
                  data-testid="request-order-link"
                  class="rounded-sm hover:underline"
                  :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
                >{{ row.orderNumber }}</RouterLink>
              </span>
            </span>
          </div>
        </template>
        <template #cell-customer="{ row }">
          <span
            data-testid="request-customer"
            class="block min-w-0 whitespace-normal wrap-anywhere"
          >{{ row.customer.name }}</span>
          <span
            data-testid="request-email"
            :title="row.customer.email"
            class="block max-w-48 truncate text-xs text-muted-foreground"
          >{{ row.customer.email }}</span>
        </template>
        <template #cell-amount="{ row }">
          <span
            data-testid="request-amount"
            class="whitespace-nowrap tabular-nums"
          >{{ amountOf(row) }}</span>
        </template>
        <template #cell-submittedAt="{ row }">
          <DateTimeCell
            testid="request-submitted-at"
            :moment="row.submittedAt"
          />
        </template>
        <template #cell-term="{ row }">
          <DateTimeCell
            v-if="row.decidedAt"
            testid="request-decided-at"
            :moment="row.decidedAt"
          />
          <div
            v-else-if="row.answerDueOn"
            class="flex flex-wrap items-center gap-2"
          >
            <span
              data-testid="request-answer-due"
              class="whitespace-nowrap"
            >do {{ formatDay(row.answerDueOn) }}</span>
            <Badge
              v-if="row.answerOverdue"
              data-testid="request-answer-overdue"
              variant="danger"
            >
              Po terminie
            </Badge>
          </div>
          <span
            v-else
            data-testid="request-answer-due"
          >—</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="request-status"
            :variant="requestStatusLabel(row.status).variant"
          >
            {{ requestStatusLabel(row.status).label }}
          </Badge>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.number"
            :actions="actionsOf(row)"
          />
        </template>

        <template #card="{ row }">
          <div class="flex flex-col gap-2">
            <div class="flex items-start justify-between gap-3">
              <span>
                <RouterLink
                  data-testid="request-link"
                  class="rounded-sm font-bold whitespace-nowrap text-heading hover:underline"
                  :to="{ name: 'return-request', params: { requestId: row.id } }"
                >
                  {{ row.number }}
                </RouterLink>
                <span
                  data-testid="request-kind"
                  class="block text-xs text-muted-foreground"
                >{{ kindLabel(row.kind) }} · {{ reasonLabel(row.reason) }}</span>
              </span>
              <Badge
                data-testid="request-status"
                :variant="requestStatusLabel(row.status).variant"
              >
                {{ requestStatusLabel(row.status).label }}
              </Badge>
            </div>
            <div class="min-w-0 text-sm">
              <span
                data-testid="request-product"
                class="block whitespace-normal wrap-anywhere text-heading"
              >{{ row.firstLine.productName }}<span
                v-if="moreLines(row)"
                class="text-muted-foreground"
              > {{ moreLines(row) }}</span></span>
              <span class="block text-xs text-muted-foreground"><span class="tabular-nums">{{ row.pieces }} szt.</span> · zamówienie {{ row.orderNumber }}</span>
            </div>
            <div class="min-w-0 text-sm">
              <span
                data-testid="request-customer"
                class="block whitespace-normal wrap-anywhere"
              >{{ row.customer.name }}</span>
              <span class="block text-xs break-all text-muted-foreground">{{ row.customer.email }}</span>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-t border-separator pt-2 text-sm">
              <span
                data-testid="request-submitted-at"
                class="text-xs text-muted-foreground"
              >Zgłoszono {{ formatDateTime(row.submittedAt) }}</span>
              <span
                v-if="row.refundAmount !== null"
                data-testid="request-amount"
                class="font-bold whitespace-nowrap tabular-nums"
              >{{ amountOf(row) }}</span>
              <span
                v-else-if="row.answerDueOn && !row.decidedAt"
                class="flex flex-wrap items-center gap-2"
              ><span data-testid="request-answer-due">Odpowiedź do {{ formatDay(row.answerDueOn) }}</span><Badge
                v-if="row.answerOverdue"
                data-testid="request-answer-overdue"
                variant="danger"
              >Po terminie</Badge></span>
            </div>
          </div>
        </template>

        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            :empty-text="emptyText"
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
