<script setup lang="ts">
import { computed } from "vue";
import { RouterLink } from "vue-router";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { SelectItem } from "@/components/ui/select";
import { canExport } from "@/csv/csvExport";
import { formatDateTime } from "@/prices/format";
import { KIND_OPTIONS, kindLabel, reasonLabel, requestStatusLabel, STATUS_OPTIONS } from "@/return-requests/format";
import { useAuthStore } from "@/stores/auth";
import { EMPTY_MESSAGE, EMPTY_SUBMITTED_MESSAGE, type KindFilter, type ReturnRequestListItem, type StatusFilter, useReturnRequestList } from "@/return-requests/useReturnRequestList";

/** The return and complaint requests of the customers (docs/features/post-sale/spec.md, „Panel”). */
const auth = useAuthStore();
const list = useReturnRequestList();
const { query, status, kind, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

const ALL = "all";
const statusText = computed(() => STATUS_OPTIONS.find((option) => option.value === status.value)?.label ?? "Wszystkie");
const kindText = computed(() => KIND_OPTIONS.find((option) => option.value === kind.value)?.label ?? "Wszystkie");
const emptyText = computed(() => (status.value === "submitted" && kind.value === "all" ? EMPTY_SUBMITTED_MESSAGE : EMPTY_MESSAGE));

function selectStatus(value: unknown): void {
  const option = STATUS_OPTIONS.find((candidate) => candidate.value === value);
  list.setStatus(option === undefined ? (ALL as StatusFilter) : option.value);
}

function selectKind(value: unknown): void {
  const option = KIND_OPTIONS.find((candidate) => candidate.value === value);
  list.setKind(option === undefined ? (ALL as KindFilter) : option.value);
}

const dateOf = (request: ReturnRequestListItem) => formatDateTime(request.submittedAt);

const columns = computed<ListColumn<ReturnRequestListItem>[]>(() => [
  { key: "number", header: "Numer", main: true },
  { key: "order", header: "Zamówienie" },
  { key: "kind", header: "Rodzaj", text: (request) => kindLabel(request.kind) },
  { key: "reason", header: "Powód", hideBelow: "lg", text: (request) => reasonLabel(request.reason) },
  { key: "pieces", header: "Sztuki", align: "right", hideBelow: "md", text: (request) => String(request.pieces) },
  { key: "submittedAt", header: "Data", hideBelow: "md", text: dateOf },
  { key: "status", header: "Status" },
]);
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Zgłoszenia"
      :crumbs="[{ label: 'Zamówienia', to: { name: 'orders' } }, { label: 'Zgłoszenia' }]"
    />

    <Card class="gap-0 py-0">
      <ListToolbar
        :filtered="filtered"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
        @clear="list.clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Status"
            :model-value="status"
            :value-text="statusText"
            testid="status-filter"
            class="md:w-52"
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
        </template>
        <template #cell-order="{ row }">
          <RouterLink
            data-testid="request-order-link"
            class="rounded-sm whitespace-nowrap hover:underline"
            :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
          >
            {{ row.orderNumber }}
          </RouterLink>
        </template>
        <template #cell-kind="{ row }">
          <span data-testid="request-kind">{{ kindLabel(row.kind) }}</span>
        </template>
        <template #cell-reason="{ row }">
          <span data-testid="request-reason">{{ reasonLabel(row.reason) }}</span>
        </template>
        <template #cell-pieces="{ row }">
          <span
            data-testid="request-pieces"
            class="tabular-nums"
          >{{ row.pieces }}</span>
        </template>
        <template #cell-submittedAt="{ row }">
          <span data-testid="request-submitted-at">{{ dateOf(row) }}</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="request-status"
            :variant="requestStatusLabel(row.status).variant"
          >
            {{ requestStatusLabel(row.status).label }}
          </Badge>
        </template>
        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            :empty-text="emptyText"
            @clear="list.clearFilters"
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
