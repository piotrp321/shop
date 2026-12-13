<script setup lang="ts">
import { Eye, Plus } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import { canChangeStock } from "@/auth/permissions";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { SelectItem } from "@/components/ui/select";
import { warehouseLabel } from "@/inventory/warehouses";
import { formatDate, formatDateTime, formatTime } from "@/prices/format";
import { routeLabel, STATUS_FILTER_OPTIONS, statusLabel, type StockTransferStatus } from "@/stock-transfers/format";
import { EMPTY_MESSAGE, type StockTransferListItem, useStockTransferList } from "@/stock-transfers/useStockTransferList";
import { useAuthStore } from "@/stores/auth";

const list = useStockTransferList();
const { query, filtered, warehouses, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range } = list;

// Only hides the action: the API checks the permission. The roles come from /api/v1/admin/me.
const auth = useAuthStore();
const canCreate = computed(() => canChangeStock(auth.staff));

const ALL = "all";
const statusFilterLabel = computed(() => STATUS_FILTER_OPTIONS.find((option) => option.value === (query.value.status ?? ALL))?.label ?? "");
const warehouseFilterLabel = computed(() => {
  const chosen = warehouses.value.find((warehouse) => warehouse.warehouseId === query.value.warehouseId);
  return chosen === undefined ? "Wszystkie" : warehouseLabel(chosen);
});

function selectStatus(value: unknown): void {
  const option = STATUS_FILTER_OPTIONS.find((candidate) => candidate.value === value);
  list.selectStatus(option === undefined || option.value === ALL ? null : (option.value as StockTransferStatus));
}

function selectWarehouse(value: unknown): void {
  const chosen = warehouses.value.find((warehouse) => warehouse.warehouseId === value);
  list.selectWarehouse(chosen?.warehouseId ?? null);
}

const header = ref<InstanceType<typeof PageHeader> | null>(null);

// „Wyczyść filtry” goes away with the filters and the list has no search field: the focus goes to the H1.
async function clearFilters(): Promise<void> {
  list.clearFilters();
  await nextTick();
  header.value?.focus();
}

const columns: ListColumn<StockTransferListItem>[] = [
  { key: "number", header: "Numer", main: true },
  { key: "route", header: "Trasa", hideBelow: "md", text: (transfer) => routeLabel(transfer.source, transfer.destination) },
  { key: "lines", header: "Pozycje", align: "right", hideBelow: "md", text: (transfer) => String(transfer.lineCount) },
  { key: "created", header: "Utworzono", hideBelow: "lg", text: (transfer) => formatDateTime(transfer.created.at) },
  { key: "units", header: "Sztuki", align: "right", hideBelow: "md", text: (transfer) => String(transfer.totalQuantity) },
  { key: "status", header: "Status" },
  { key: "actions", header: "Akcje", align: "right" },
];

const actionsOf = (transfer: StockTransferListItem): RowAction[] => [
  { key: "show", label: "Pokaż", icon: Eye, to: { name: "stock-transfer", params: { id: transfer.transferId } } },
];
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      ref="header"
      title="Przesunięcia międzymagazynowe"
      :crumbs="[{ label: 'Magazyn' }, { label: 'Przesunięcia' }]"
    />

    <Card class="gap-0 py-0">
      <ListToolbar
        :filtered="filtered"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
        @clear="clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Status"
            :model-value="query.status ?? ALL"
            :value-text="statusFilterLabel"
            testid="status-filter"
            class="md:w-52"
            @update:model-value="selectStatus"
          >
            <SelectItem
              v-for="option in STATUS_FILTER_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <ListSelect
            label="Magazyn"
            :model-value="query.warehouseId ?? ALL"
            :value-text="warehouseFilterLabel"
            testid="warehouse-filter"
            class="md:w-64"
            :disabled="warehouses.length === 0"
            @update:model-value="selectWarehouse"
          >
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="warehouse in warehouses"
              :key="warehouse.warehouseId"
              :value="warehouse.warehouseId"
            >
              {{ warehouseLabel(warehouse) }}
            </SelectItem>
          </ListSelect>
        </template>
        <template #actions>
          <Button
            v-if="canCreate"
            as-child
          >
            <RouterLink
              data-testid="add-stock-transfer"
              :to="{ name: 'stock-transfer-new' }"
            >
              <Plus aria-hidden="true" />
              Nowe przesunięcie
            </RouterLink>
          </Button>
        </template>
      </ListToolbar>

      <DataTable
        label="Lista przesunięć"
        :columns="columns"
        :rows="items"
        :row-key="(transfer: StockTransferListItem) => transfer.transferId"
        row-testid="stock-transfer-row"
        error-testid="stock-transfers-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-number="{ row }">
          <RouterLink
            data-testid="transfer-link"
            class="rounded-sm font-bold whitespace-nowrap text-heading hover:underline"
            :to="{ name: 'stock-transfer', params: { id: row.transferId } }"
          >
            {{ row.number }}
          </RouterLink>
        </template>
        <template #cell-route="{ row }">
          <span
            data-testid="transfer-route"
            class="flex flex-col"
          >
            <span class="font-semibold break-words text-heading">{{ routeLabel(row.source, row.destination) }}</span>
            <span class="text-xs break-words text-muted-foreground">{{ row.source.name }} → {{ row.destination.name }}</span>
          </span>
        </template>
        <template #cell-lines="{ row }">
          <span
            data-testid="transfer-lines"
            class="tabular-nums"
          >{{ row.lineCount }}</span>
        </template>
        <template #cell-units="{ row }">
          <span
            data-testid="transfer-units"
            class="font-bold tabular-nums text-heading"
          >{{ row.totalQuantity }}</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="transfer-status"
            :variant="statusLabel(row.status).variant"
          >
            {{ statusLabel(row.status).label }}
          </Badge>
        </template>
        <template #cell-created="{ row }">
          <time
            data-testid="transfer-created"
            :datetime="row.created.at"
            class="flex flex-col whitespace-nowrap"
          >
            <span class="text-heading">{{ formatDate(row.created.at) }}</span>
            <span class="text-xs text-muted-foreground">{{ formatTime(row.created.at) }}</span>
          </time>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.number"
            :actions="actionsOf(row)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            :empty-text="EMPTY_MESSAGE"
            @clear="clearFilters"
          >
            <template
              v-if="canCreate"
              #action
            >
              <Button as-child>
                <RouterLink
                  data-testid="empty-add-stock-transfer"
                  :to="{ name: 'stock-transfer-new' }"
                >
                  <Plus aria-hidden="true" />
                  Nowe przesunięcie
                </RouterLink>
              </Button>
            </template>
          </ListEmpty>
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
          @previous="list.goPrevious"
          @next="list.goNext"
        />
      </div>
    </Card>
  </div>
</template>
