<script setup lang="ts">
import { can } from "@/auth/permissions";
import { useMediaQuery } from "@vueuse/core";
import { ClipboardPen, History, PackagePlus, Warehouse } from "lucide-vue-next";
import { computed, nextTick, onMounted, ref, useId, watch } from "vue";
import CategoryCombobox from "@/components/CategoryCombobox.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import { canExport } from "@/csv/csvExport";
import DegradedNotice from "@/components/list/DegradedNotice.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { SelectItem } from "@/components/ui/select";
import { useCategoryTree } from "@/composables/useCategoryTree";
import { variantName } from "@/lib/variantName";
import { levelLabel, physicalLevelLabel } from "@/inventory/format";
import { useWarehouses, warehouseLabel } from "@/inventory/warehouses";
import { Button } from "@/components/ui/button";
import { thumbnailSources } from "@/products/thumbnail";
import StockDialogs from "@/inventory/StockDialogs.vue";
import {
  EMPTY_MESSAGE,
  LEVEL_EXCLUDES_MESSAGE,
  LEVEL_FILTERS,
  MAX_SEARCH_LENGTH,
  type StockRow,
  useStockList,
  WAREHOUSE_EXCLUDES_LEVEL_MESSAGE,
} from "@/inventory/useStockList";
import { useAuthStore } from "@/stores/auth";

const categories = useCategoryTree();
const list = useStockList({ nodes: categories.nodes, loaded: categories.loaded });
const { search, searchHint, query, filtered, items, rows, loading, loaded, error, forbidden, degraded, hasPrevious, hasNext, pageNumber, range, total, receiveStock, correctStock } = list;

// The filter „Poziom”: while a level is on, the search and the category are off and the description says why.
const levelHintId = useId();
const ALL_LEVELS = "all";
const levelFilterLabel = computed(() => (list.level.value === null ? "Wszystkie" : LEVEL_FILTERS.find((filter) => filter.value === list.level.value)?.label));
const levelHint = computed(() => {
  if (list.level.value !== null) {
    return LEVEL_EXCLUDES_MESSAGE;
  }
  return list.warehouse.value === null ? null : WAREHOUSE_EXCLUDES_LEVEL_MESSAGE;
});

// The filter „Magazyn”: all warehouses, or one; with one the numbers are of that warehouse (decision D7 B).
const warehouses = useWarehouses();
const warehouseErrorId = useId();
onMounted(() => void warehouses.load());
const ALL_WAREHOUSES = "all";
const warehouseFilterLabel = computed(() => {
  const id = list.warehouse.value;
  if (id === null) {
    return "Wszystkie";
  }
  const found = warehouses.items.value.find((warehouse) => warehouse.warehouseId === id);
  return found === undefined ? "Wybrany magazyn" : warehouseLabel(found);
});

// Only hides the actions: the API checks the permission on every change. The roles come from /api/v1/admin/me.
const auth = useAuthStore();
const canChangeStock = computed(() => can(auth.staff, "inventory.stock.change"));

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);
const dialogs = ref<InstanceType<typeof StockDialogs> | null>(null);

// „Wyczyść filtry” goes away with the filters, so the focus goes to the search field.
async function clearFilters() {
  list.clearFilters();
  await nextTick();
  toolbar.value?.focusSearch();
}

// The pager keeps the old rows until the answer to a new query, but the columns and the cells follow the chosen
// warehouse at once: rows of another scope would show its numbers under the headers of this one, so until the answer
// the table shows its loading state instead.
const shownWarehouse = ref(list.warehouse.value);
watch(loading, (now) => {
  if (!now) {
    shownWarehouse.value = list.warehouse.value;
  }
});
const scopeChanging = computed(() => loading.value && list.warehouse.value !== shownWarehouse.value);
const shownRows = computed(() => (scopeChanging.value ? [] : rows.value));
// Below 640 px a variant is a card with its product, as on the list of orders (one layout at a time).
const phone = useMediaQuery("(max-width: 639.98px)");

// The reservations are of the variant, not of a warehouse: scoped to one, the list shows its physical units, the units on
// their way to it and their level, without the reserved and the available ones (decision D7 B).
const columns = computed<ListColumn<StockRow>[]>(() =>
  list.warehouse.value === null
    ? [
        { key: "variant", header: "Wariant", main: true },
        { key: "physical", header: "Fizycznie", align: "right" },
        { key: "reserved", header: "Zarezerwowane", align: "right", hideBelow: "lg", text: (row) => number(row.stock?.reserved) },
        { key: "available", header: "Dostępne", align: "right" },
        { key: "inTransit", header: "W drodze", align: "right", hideBelow: "lg", text: (row) => String(row.inTransit) },
        { key: "level", header: "Poziom" },
        { key: "actions", header: "Akcje", align: "right" },
      ]
    : [
        { key: "variant", header: "Wariant", main: true },
        { key: "physical", header: "Fizycznie", align: "right" },
        { key: "inTransit", header: "W drodze", align: "right" },
        { key: "level", header: "Stan fizyczny" },
        { key: "actions", header: "Akcje", align: "right" },
      ],
);

// A variant without a stock record has no numbers: the panel shows a dash and does not make up a level for it.
const number = (value: number | undefined) => (value === undefined ? "—" : String(value));


const rowActions = computed<RowAction[]>(() => [
  ...(canChangeStock.value
    ? [
        { key: "receive", label: "Przyjęcie", icon: PackagePlus, testid: "receive-stock" },
        { key: "correct", label: "Korekta", icon: ClipboardPen, testid: "correct-stock" },
      ]
    : []),
  { key: "warehouses", label: "Magazyny", icon: Warehouse, testid: "show-warehouses" },
  { key: "history", label: "Historia", icon: History, testid: "show-history" },
]);

function onAction(key: string, row: StockRow, trigger: HTMLElement): void {
  if (key === "receive") {
    dialogs.value?.openReceipt(row, trigger);
  } else if (key === "correct") {
    dialogs.value?.openCorrection(row, trigger);
  } else if (key === "warehouses") {
    dialogs.value?.openWarehouses(row, trigger);
  } else {
    dialogs.value?.openHistory(row, trigger);
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      ref="header"
      title="Stany magazynowe"
      :crumbs="[{ label: 'Magazyn' }, { label: 'Stany magazynowe' }]"
    />

    <Card class="gap-0 py-0">
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        search-label="Szukaj po nazwie produktu lub SKU wariantu"
        search-placeholder="Szukaj po nazwie lub SKU"
        :search-max="MAX_SEARCH_LENGTH"
        :search-hint="searchHint"
        :search-disabled="list.level.value !== null"
        :search-described-by="list.level.value === null ? undefined : levelHintId"
        :filtered="filtered"
        :per-page="query.perPage"
        :sort-options="list.sortOptions.value"
        :sort="list.sort.value"
        sort-placeholder="Wg produktu"
        @update:per-page="list.setPerPage"
        @update:sort="list.setSort"
        @clear="clearFilters"
      >
        <template #filters>
          <CategoryCombobox
            data-testid="category-filter"
            class="w-full sm:w-64"
            label="Kategoria"
            inline-label
            placeholder="Wszystkie kategorie"
            :nodes="categories.nodes.value"
            :model-value="query.category"
            deselectable
            :disabled="categories.nodes.value.length === 0 || list.level.value !== null"
            :described-by="list.level.value === null ? undefined : levelHintId"
            @update:model-value="list.selectCategory(($event as string | null) ?? null)"
          />
          <div class="flex flex-col gap-1.5 md:w-64">
            <ListSelect
              label="Magazyn"
              :model-value="list.warehouse.value ?? ALL_WAREHOUSES"
              :value-text="warehouseFilterLabel"
              testid="warehouse-filter"
              :disabled="warehouses.loading.value || warehouses.error.value !== null"
              :described-by="warehouses.error.value === null ? undefined : warehouseErrorId"
              @update:model-value="list.selectWarehouse($event === ALL_WAREHOUSES ? null : String($event))"
            >
              <SelectItem :value="ALL_WAREHOUSES">
                Wszystkie
              </SelectItem>
              <SelectItem
                v-for="warehouse in warehouses.items.value"
                :key="warehouse.warehouseId"
                :value="warehouse.warehouseId"
              >
                {{ warehouseLabel(warehouse) }}
              </SelectItem>
            </ListSelect>
            <p
              v-if="warehouses.error.value !== null"
              :id="warehouseErrorId"
              role="alert"
              data-testid="warehouse-filter-error"
              class="flex flex-wrap items-center gap-2 text-xs text-destructive"
            >
              {{ warehouses.error.value }}
              <Button
                type="button"
                variant="outline"
                size="sm"
                data-testid="warehouse-filter-retry"
                @click="warehouses.load()"
              >
                Spróbuj ponownie
              </Button>
            </p>
          </div>
          <div class="flex flex-col gap-1.5 md:w-52">
            <ListSelect
              label="Poziom"
              :model-value="list.level.value ?? ALL_LEVELS"
              :value-text="levelFilterLabel ?? ''"
              :disabled="list.warehouse.value !== null"
              :described-by="list.warehouse.value === null ? undefined : levelHintId"
              testid="level-filter"
              @update:model-value="list.selectLevel(LEVEL_FILTERS.find((filter) => filter.value === $event)?.value ?? null)"
            >
              <SelectItem :value="ALL_LEVELS">
                Wszystkie
              </SelectItem>
              <SelectItem
                v-for="filter in LEVEL_FILTERS"
                :key="filter.value"
                :value="filter.value"
              >
                {{ filter.label }}
              </SelectItem>
            </ListSelect>
            <p
              :id="levelHintId"
              role="status"
              data-testid="level-hint"
              class="max-w-52 text-xs text-muted-foreground empty:hidden"
            >
              {{ levelHint }}
            </p>
          </div>
        </template>
        <template #actions>
          <CsvExportButton
            v-if="canExport(auth.staff, 'stock') && !forbidden"
            type="stock"
            :filters="list.exportFilters"
          />
        </template>
      </ListToolbar>

      <Alert
        v-if="categories.error.value"
        data-testid="categories-error"
        class="m-4 w-auto"
      >
        {{ categories.error.value }}
      </Alert>

      <DegradedNotice :degraded="degraded" />

      <DataTable
        label="Lista stanów magazynowych"
        :columns="columns"
        :rows="shownRows"
        :row-key="(row: StockRow) => row.variantId"
        row-testid="stock-row"
        :group-key="(row: StockRow) => row.productId"
        group-testid="product-row"
        :cards="phone"
        error-testid="stock-error"
        :loading="loading"
        :loaded="loaded && !scopeChanging"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #group="{ row }">
          <div class="flex items-center gap-3">
            <img
              v-if="row.image && thumbnailSources(row.image.variants)"
              data-testid="product-image"
              class="size-10.5 shrink-0 rounded-md object-cover"
              :src="thumbnailSources(row.image.variants)!.src"
              :srcset="thumbnailSources(row.image.variants)!.srcset"
              sizes="42px"
              width="42"
              height="42"
              :alt="row.image.alt"
            >
            <span
              data-testid="name"
              class="font-bold text-heading"
            >{{ row.name }}</span>
          </div>
        </template>
        <template #cell-variant="{ row }">
          <span
            data-testid="variant-label"
            class="block break-words"
          >{{ row.label === "" ? "Wariant domyślny" : row.label }}</span>
          <span
            v-if="row.sku !== ''"
            data-testid="variant-sku"
            class="block text-xs text-muted-foreground"
          >SKU: {{ row.sku }}</span>
        </template>
        <template #cell-physical="{ row }">
          <span
            data-testid="physical"
            class="whitespace-nowrap"
          >{{ row.warehouse === null ? number(row.stock?.physical) : row.warehouse.physical }}</span>
        </template>
        <template #cell-inTransit="{ row }">
          <span
            data-testid="in-transit"
            class="whitespace-nowrap"
          >{{ row.inTransit }}</span>
        </template>
        <template #cell-reserved="{ row }">
          <span
            data-testid="reserved"
            class="whitespace-nowrap"
          >{{ number(row.stock?.reserved) }}</span>
        </template>
        <template #cell-available="{ row }">
          <span
            data-testid="available"
            class="font-bold whitespace-nowrap text-heading"
          >{{ number(row.stock?.available) }}</span>
        </template>
        <template #cell-level="{ row }">
          <Badge
            v-if="row.warehouse"
            data-testid="level"
            :variant="physicalLevelLabel(row.warehouse.level).variant"
          >
            {{ physicalLevelLabel(row.warehouse.level).label }}
          </Badge>
          <Badge
            v-else-if="row.stock"
            data-testid="level"
            :data-matches-level="row.matchesLevel"
            :class="row.matchesLevel ? 'ring-2 ring-ring ring-offset-1' : undefined"
            :variant="levelLabel(row.stock.level).variant"
          >
            {{ levelLabel(row.stock.level).label }}<span
              v-if="row.matchesLevel"
              class="sr-only"
            >, pasuje do filtra</span>
          </Badge>
          <span
            v-else
            data-testid="level"
            :data-matches-level="row.matchesLevel"
          >—</span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="variantName(row)"
            :actions="rowActions"
            @select="(key, trigger) => onAction(key, row, trigger)"
          />
        </template>
        <template #card="{ row }">
          <div class="flex flex-col gap-2">
            <div class="min-w-0">
              <span
                data-testid="name"
                class="block font-bold break-words text-heading"
              >{{ row.name }}</span>
              <span
                data-testid="variant-label"
                class="block text-sm break-words"
              >{{ row.label === "" ? "Wariant domyślny" : row.label }}</span>
              <span
                v-if="row.sku !== ''"
                data-testid="variant-sku"
                class="block text-xs text-muted-foreground wrap-anywhere"
              >SKU: {{ row.sku }}</span>
            </div>
            <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
              <span>Fizycznie: <span
                data-testid="physical"
                class="tabular-nums"
              >{{ row.warehouse === null ? number(row.stock?.physical) : row.warehouse.physical }}</span></span>
              <span v-if="row.warehouse === null">Dostępne: <span
                data-testid="available"
                class="font-bold text-heading tabular-nums"
              >{{ number(row.stock?.available) }}</span></span>
              <span>W drodze: <span
                data-testid="in-transit"
                class="tabular-nums"
              >{{ row.inTransit }}</span></span>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2">
              <Badge
                v-if="row.warehouse"
                data-testid="level"
                :variant="physicalLevelLabel(row.warehouse.level).variant"
              >
                {{ physicalLevelLabel(row.warehouse.level).label }}
              </Badge>
              <Badge
                v-else-if="row.stock"
                data-testid="level"
                :variant="levelLabel(row.stock.level).variant"
              >
                {{ levelLabel(row.stock.level).label }}
              </Badge>
              <span
                v-else
                data-testid="level"
              >—</span>
              <RowActions
                :name="variantName(row)"
                :actions="rowActions"
                @select="(key, trigger) => onAction(key, row, trigger)"
              />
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
          noun="produkty"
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

    <StockDialogs
      ref="dialogs"
      :rows="rows"
      :receive-stock="receiveStock"
      :correct-stock="correctStock"
      :fallback-focus="() => header?.heading ?? null"
    />
  </div>
</template>
