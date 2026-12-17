<script setup lang="ts">
import { useMediaQuery } from "@vueuse/core";
import { Activity, ExternalLink, Eye, Image as ImageIcon, ListFilter, PackageCheck, Pencil, Plus, Tag } from "lucide-vue-next";
import { computed, nextTick, ref, watch } from "vue";
import { RouterLink } from "vue-router";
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
import ViewToggle from "@/components/list/ViewToggle.vue";
import PageHeader from "@/components/PageHeader.vue";
import RatingStars from "@/components/RatingStars.vue";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { SelectItem } from "@/components/ui/select";
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { ariaSortOf, DEFAULT_PRODUCT_SORT } from "@/composables/listSort";
import { useCategoryTree } from "@/composables/useCategoryTree";
import { readUrl } from "@/config";
import { formatDateTime, formatMoneyRange } from "@/prices/format";
import { can } from "@/auth/permissions";
import { offerChangeLabel } from "@/products/offerAccess";
import BrandFilter from "@/products/BrandFilter.vue";
import { AVAILABILITY_FILTERS, IMAGES_FILTERS, labelOf, STATUS_FILTERS } from "@/products/filterOptions";
import PriceRangeFilter from "@/products/PriceRangeFilter.vue";
import ProductFilterPanel from "@/products/ProductFilterPanel.vue";
import ProductStats from "@/products/ProductStats.vue";
import ProductTile from "@/products/ProductTile.vue";
import { productStoreUrl } from "@/products/storeUrl";
import { thumbnailSources } from "@/products/thumbnail";
import { useIndexingConfirmation } from "@/products/useIndexingConfirmation";
import { EMPTY_MESSAGE, MAX_SEARCH_LENGTH, type ProductListItem, type ProductStatus, useProductList } from "@/products/useProductList";
import { useProductStats } from "@/products/useProductStats";
import { useAuthStore } from "@/stores/auth";

const categories = useCategoryTree();
const list = useProductList({ nodes: categories.nodes, loaded: categories.loaded });
const stats = useProductStats();
const { search, searchHint, query, filtered, items, loading, loaded, error, forbidden, degraded, hasPrevious, hasNext, pageNumber, range, total } = list;

const grid = computed(() => query.value.view === "grid");

// The list reads the search index: a product the staff member has just written shows once the index has it (spec D12).
const indexing = useIndexingConfirmation(() => list.refresh());
// A page read from the database already shows the writes: the list does not wait for the index.
watch(degraded, (fromDatabase) => {
  if (fromDatabase) {
    indexing.settleFromDatabase();
  }
});

// Only hides the action: the API checks the permission. The roles come from /api/v1/admin/me.
const auth = useAuthStore();
const canAdd = computed(() => can(auth.staff, "catalog.products.manage"));

const storeUrl = readUrl("VITE_STORE_URL");

const statusLabels: Record<ProductStatus, string> = { draft: "Szkic", published: "Opublikowany" };


const RATING = new Intl.NumberFormat("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 });

// The headers that sort the list: the first press gives the first order, the next one the opposite.
const SORT_ORDERS: Record<string, [string, string]> = { product: ["name", "-name"], price: ["price", "-price"], updated: ["-updatedAt", "updatedAt"] };
const SORT_KEYS: Record<string, string> = { product: "name", price: "price", updated: "updatedAt" };

function sortBy(column: string): void {
  const orders = SORT_ORDERS[column];
  if (orders !== undefined) {
    list.setSort(query.value.sort === orders[0] ? orders[1] : orders[0]);
  }
}

function plainDate(moment: string | null): string {
  return moment === null ? "—" : formatDateTime(moment);
}

// The header of the column the list is sorted by says so with aria-sort and an arrow.
const columns = computed<ListColumn<ProductListItem>[]>(() => [
  { key: "product", header: "Produkt", main: true, sortable: true, sort: ariaSortOf(query.value.sort, SORT_KEYS.product!) },
  { key: "code", header: "Kod", hideBelow: "md", text: (product) => product.code },
  { key: "category", header: "Kategoria", hideBelow: "xl", text: (product) => product.mainCategory.name },
  { key: "availability", header: "Dostępność" },
  { key: "price", header: "Cena", sortable: true, sort: ariaSortOf(query.value.sort, SORT_KEYS.price!) },
  { key: "variants", header: "Warianty", align: "right", hideBelow: "xl", text: (product) => String(product.variantCount) },
  { key: "rating", header: "Ocena", hideBelow: "xl", text: (product) => (product.rating ? `${RATING.format(product.rating.average)} (${product.rating.count})` : "—") },
  { key: "status", header: "Status" },
  { key: "published", header: "Opublikowano", hideBelow: "xl", text: (product) => plainDate(product.publishedAt) },
  { key: "updated", header: "Ostatnia zmiana", hideBelow: "2xl", text: (product) => formatDateTime(product.updatedAt), sortable: true, sort: ariaSortOf(query.value.sort, SORT_KEYS.updated!) },
  { key: "actions", header: "Akcje", align: "right", sticky: true },
]);

// „Edytuj” only for a role that can change products, or its prices or stocks (the form is read-only then, with the card
// „Ceny i stany” working); „Zobacz” is the read-only preview.
const offerLabel = computed(() => offerChangeLabel(auth.staff));
function actionsOf(product: ProductListItem): RowAction[] {
  const actions: RowAction[] = [{ key: "view", label: "Zobacz", icon: Eye, to: { name: "product", params: { id: product.id } } }];
  if (canAdd.value || offerLabel.value !== null) {
    actions.push({ key: "edit", label: canAdd.value ? "Edytuj" : (offerLabel.value ?? "Edytuj"), icon: Pencil, to: { name: "product-edit", params: { id: product.id } } });
  }
  if (product.status === "published") {
    actions.push({ key: "preview", label: "Podgląd w sklepie", icon: ExternalLink, href: productStoreUrl(storeUrl, product), external: true });
  }
  return actions;
}

// The date, and under it the time with the seconds; the text of the whole stays „date, time” for a reader.
function dateAndTime(moment: string): { date: string; time: string | null } {
  const [date = "", time] = formatDateTime(moment).split(", ");
  return { date, time: time ?? null };
}

const NUMBER = new Intl.NumberFormat("pl-PL");

/** „1 produkt”, „3 produkty”, „12 produktów”; with a total that stopped at the limit „ponad 10 000 produktów”. */
const countText = computed(() => {
  const count = total.value;
  if (count === null) {
    return "Produkty";
  }
  const value = count.value;
  const lastTwo = value % 100;
  const noun = value === 1 ? "produkt" : value % 10 >= 2 && value % 10 <= 4 && (lastTwo < 12 || lastTwo > 14) ? "produkty" : "produktów";
  return count.capped ? `ponad ${NUMBER.format(value)} produktów` : `${NUMBER.format(value)} ${noun}`;
});

// The filter panel of the grid stands in the left column from 1024 px and in a drawer below.
const wide = useMediaQuery("(min-width: 1024px)");
// Below 640 px the rows are cards, as on the list of orders (one layout at a time, the rows are never in the DOM twice).
const phone = useMediaQuery("(max-width: 639.98px)");
const filtersOpen = ref(false);
watch(wide, (isWide) => {
  if (isWide) {
    filtersOpen.value = false;
  }
});

const header = ref<InstanceType<typeof PageHeader> | null>(null);
// „Wyczyść filtry” goes away with the filters, so the focus goes to the search field (of the table) or to the heading (grid).
const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);

function focusAfterClear() {
  if (grid.value) {
    header.value?.focus();
  } else {
    toolbar.value?.focusSearch();
  }
}

// „Odśwież listę” goes away with the message, so the focus goes to the search field.
async function refreshByHand() {
  await indexing.refreshNow();
  await nextTick();
  focusAfterClear();
}

async function clearFilters() {
  list.clearFilters();
  await nextTick();
  focusAfterClear();
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      ref="header"
      title="Produkty"
      :crumbs="[{ label: 'Katalog' }, { label: 'Produkty' }]"
    />

    <ProductStats
      v-if="!grid"
      :stats="stats"
    />

    <!-- The grid: the header card, the filter panel on the left and the tiles on the right (docs/features/admin-products). -->
    <template v-if="grid">
      <Card class="py-4">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5">
          <div class="flex items-center gap-4">
            <Button
              v-if="!wide"
              type="button"
              variant="outline"
              size="icon"
              aria-label="Filtry"
              data-testid="open-filters"
              @click="filtersOpen = true"
            >
              <ListFilter aria-hidden="true" />
            </Button>
            <h2
              data-testid="product-count"
              class="text-lg font-semibold text-heading"
            >
              {{ countText }}
            </h2>
          </div>
          <div class="flex items-center gap-2.5">
            <ViewToggle
              view="grid"
              @update:view="list.setView"
            />
            <Button
              v-if="canAdd"
              as-child
              variant="default"
            >
              <RouterLink
                data-testid="add-product"
                :to="{ name: 'product-new' }"
              >
                <Plus aria-hidden="true" />
                Dodaj produkt
              </RouterLink>
            </Button>
          </div>
        </div>
      </Card>

      <Sheet
        v-if="!wide"
        v-model:open="filtersOpen"
      >
        <SheetContent
          side="left"
          class="w-80 max-w-[90vw] gap-0 overflow-y-auto p-0 sm:max-w-80"
        >
          <SheetHeader>
            <SheetTitle>Filtry</SheetTitle>
            <SheetDescription class="sr-only">
              Filtry listy produktów
            </SheetDescription>
          </SheetHeader>
          <ProductFilterPanel
            :list="list"
            :categories="categories.nodes.value"
            @clear="clearFilters"
          />
        </SheetContent>
      </Sheet>

      <div class="grid grid-cols-1 items-start gap-2.5 lg:grid-cols-4">
        <Card
          v-if="wide"
          class="gap-0 py-0"
        >
          <ProductFilterPanel
            :list="list"
            :categories="categories.nodes.value"
            @clear="clearFilters"
          />
        </Card>
        <div class="flex min-w-0 flex-col gap-2.5 lg:col-span-3">
          <Alert
            v-if="categories.error.value"
            data-testid="categories-error"
          >
            {{ categories.error.value }}
          </Alert>
          <DegradedNotice :degraded="degraded" />
          <div
            data-testid="indexing-notice"
            role="status"
            aria-live="polite"
            class="flex flex-wrap items-center gap-3 text-sm [&:not(:empty)]:my-1"
          >
            <template v-if="indexing.message.value">
              <span>{{ indexing.message.value }}</span>
              <Button
                v-if="indexing.state.value === 'late'"
                data-testid="indexing-refresh"
                variant="outline"
                size="sm"
                @click="refreshByHand"
              >
                Odśwież listę
              </Button>
            </template>
          </div>
          <DataTable
            label="Lista produktów"
            tiles
            :columns="[]"
            :rows="items"
            :row-key="(product: ProductListItem) => product.id"
            row-testid="product-row"
            :loading="loading"
            :loaded="loaded"
            :error="error"
            :forbidden="forbidden"
            :retry="list.retry"
          >
            <template #error-actions>
              <Button
                v-if="list.indexRefusal.value"
                type="button"
                variant="outline"
                size="sm"
                data-testid="error-clear-filters"
                @click="clearFilters"
              >
                Wyczyść filtry
              </Button>
            </template>
            <template #card="{ row }">
              <ProductTile
                :product="row"
                :can-edit="canAdd"
              />
            </template>
            <template #empty>
              <Card>
                <ListEmpty
                  :filtered="filtered"
                  :later-page="hasPrevious"
                  :empty-text="EMPTY_MESSAGE"
                  @clear="clearFilters"
                >
                  <template
                    v-if="canAdd"
                    #action
                  >
                    <Button as-child>
                      <RouterLink
                        data-testid="empty-add-product"
                        :to="{ name: 'product-new' }"
                      >
                        <Plus aria-hidden="true" />
                        Dodaj produkt
                      </RouterLink>
                    </Button>
                  </template>
                </ListEmpty>
              </Card>
            </template>
          </DataTable>
          <div
            v-if="loaded && (items.length > 0 || hasPrevious)"
            class="my-2.5"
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
        </div>
      </div>
    </template>

    <Card
      v-else
      class="gap-0 py-0"
    >
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        variant="paces"
        search-label="Szukaj po nazwie albo kodzie produktu"
        search-placeholder="Szukaj po nazwie albo kodzie"
        :search-max="MAX_SEARCH_LENGTH"
        :search-hint="searchHint"
        :filtered="filtered"
        :per-page="query.perPage"
        :sort-options="list.sortOptions"
        :sort="query.sort === DEFAULT_PRODUCT_SORT ? null : query.sort"
        @update:sort="list.setSort"
        @update:per-page="list.setPerPage"
        @clear="clearFilters"
      >
        <template #filters>
          <CategoryCombobox
            data-testid="category-filter"
            class="w-full md:w-44"
            label="Kategoria"
            inline-label
            :icon="Tag"
            placeholder="Kategoria"
            :nodes="categories.nodes.value"
            :model-value="query.category"
            deselectable
            :disabled="categories.nodes.value.length === 0"
            @update:model-value="list.selectCategory(($event as string | null) ?? null)"
          />
          <ListSelect
            label="Status"
            :icon="Activity"
            empty-value="all"
            :model-value="query.status ?? 'all'"
            :value-text="labelOf(STATUS_FILTERS, query.status)"
            testid="status-filter"
            class="md:w-36"
            @update:model-value="list.selectStatus($event === 'draft' || $event === 'published' ? $event : null)"
          >
            <SelectItem
              v-for="option in STATUS_FILTERS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <ListSelect
            label="Dostępność"
            :icon="PackageCheck"
            empty-value="all"
            :model-value="query.availability ?? 'all'"
            :value-text="labelOf(AVAILABILITY_FILTERS, query.availability)"
            testid="availability-filter"
            class="md:w-40"
            @update:model-value="list.selectAvailability($event === 'available' || $event === 'unavailable' ? $event : null)"
          >
            <SelectItem
              v-for="option in AVAILABILITY_FILTERS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <div class="w-full md:w-36">
            <PriceRangeFilter
              :min="query.priceMin"
              :max="query.priceMax"
              @apply="list.selectPrice($event.min, $event.max)"
            />
          </div>
          <div class="w-full md:w-36">
            <BrandFilter
              :brands="query.brand ?? []"
              @change="list.selectBrands($event)"
            />
          </div>
          <ListSelect
            label="Zdjęcia"
            :icon="ImageIcon"
            empty-value="all"
            :model-value="query.images ?? 'all'"
            :value-text="labelOf(IMAGES_FILTERS, query.images)"
            testid="images-filter"
            class="md:w-36"
            @update:model-value="list.selectImages($event === 'none' ? 'none' : null)"
          >
            <SelectItem
              v-for="option in IMAGES_FILTERS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
        </template>
        <template #actions>
          <ViewToggle
            view="list"
            @update:view="list.setView"
          />
          <CsvExportButton
            v-if="canExport(auth.staff, 'prices') && !forbidden"
            type="prices"
            label="Eksportuj ceny"
            :filters="list.exportFilters"
          />
          <CsvExportButton
            v-if="canExport(auth.staff, 'products') && !forbidden"
            type="products"
            :filters="list.exportFilters"
          />
          <!-- The main action of the list last, after the exports (A-11). -->
          <Button
            v-if="canAdd"
            as-child
            variant="default"
          >
            <RouterLink
              data-testid="add-product"
              :to="{ name: 'product-new' }"
            >
              <Plus aria-hidden="true" />
              Dodaj produkt
            </RouterLink>
          </Button>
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

      <div
        data-testid="indexing-notice"
        role="status"
        aria-live="polite"
        class="flex flex-wrap items-center gap-3 text-sm [&:not(:empty)]:mx-4 [&:not(:empty)]:my-3"
      >
        <template v-if="indexing.message.value">
          <span>{{ indexing.message.value }}</span>
          <Button
            v-if="indexing.state.value === 'late'"
            data-testid="indexing-refresh"
            variant="outline"
            size="sm"
            @click="refreshByHand"
          >
            Odśwież listę
          </Button>
        </template>
      </div>

      <DataTable
        label="Lista produktów"
        :columns="columns"
        :rows="items"
        :row-key="(product: ProductListItem) => product.id"
        row-testid="product-row"
        :cards="phone"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
        @sort="sortBy"
      >
        <template #error-actions>
          <Button
            v-if="list.indexRefusal.value"
            type="button"
            variant="outline"
            size="sm"
            data-testid="error-clear-filters"
            @click="clearFilters"
          >
            Wyczyść filtry
          </Button>
        </template>
        <template #lead="{ row }">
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
            v-else
            data-testid="product-placeholder"
            class="flex size-10.5 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
          >
            <ImageIcon
              class="size-5"
              aria-hidden="true"
            />
          </span>
        </template>
        <template #cell-product="{ row }">
          <RouterLink
            data-testid="product-link"
            class="line-clamp-2 block min-w-40 rounded-sm font-semibold break-words text-heading hover:text-interface"
            :to="{ name: 'product', params: { id: row.id } }"
          >
            {{ row.name }}
          </RouterLink>
          <p
            v-if="row.brand"
            data-testid="product-brand"
            class="text-2xs break-words text-muted-foreground"
          >
            {{ row.brand }}
          </p>
        </template>
        <template #cell-code="{ row }">
          <span
            data-testid="product-code"
            class="block max-w-20 truncate"
            :title="row.code"
          >{{ row.code }}</span>
        </template>
        <template #cell-category="{ row }">
          <span data-testid="product-category">{{ row.mainCategory.name }}</span>
        </template>
        <template #cell-availability="{ row }">
          <Badge
            data-testid="product-availability"
            :variant="row.purchasable ? 'success' : 'danger'"
          >
            {{ row.purchasable ? "Dostępny" : "Niedostępny" }}
          </Badge>
        </template>
        <template #cell-price="{ row }">
          <span
            data-testid="product-price"
            class="whitespace-nowrap tabular-nums"
          >{{ row.price ? formatMoneyRange(row.price.from, row.price.to, "PLN") : "—" }}</span>
        </template>
        <template #cell-variants="{ row }">
          <span
            data-testid="variant-count"
            class="tabular-nums"
          >{{ row.variantCount }}</span>
        </template>
        <template #cell-rating="{ row }">
          <span
            v-if="row.rating"
            data-testid="product-rating"
            class="flex items-center gap-1.5 whitespace-nowrap"
          >
            <RatingStars :average="row.rating.average" />
            <span class="font-semibold text-muted-foreground">({{ row.rating.count }})</span>
          </span>
          <span
            v-else
            data-testid="product-rating"
            class="text-muted-foreground"
          >—</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="product-status"
            :variant="row.status === 'published' ? 'success' : 'warning'"
          >
            {{ statusLabels[row.status] }}
          </Badge>
        </template>
        <template #cell-published="{ row }">
          <span
            v-if="row.publishedAt"
            data-testid="product-published"
          >
            <span>{{ dateAndTime(row.publishedAt).date }}</span><template v-if="dateAndTime(row.publishedAt).time"><span class="sr-only">, </span><span class="block text-xs text-muted-foreground">{{ dateAndTime(row.publishedAt).time }}</span></template>
          </span>
          <span
            v-else
            data-testid="product-published"
            class="text-muted-foreground"
          >—</span>
        </template>
        <template #cell-updated="{ row }">
          <span data-testid="product-updated">
            <span>{{ dateAndTime(row.updatedAt).date }}</span><template v-if="dateAndTime(row.updatedAt).time"><span class="sr-only">, </span><span class="block text-xs text-muted-foreground">{{ dateAndTime(row.updatedAt).time }}</span></template>
          </span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.name"
            :actions="actionsOf(row)"
          />
        </template>
        <template #card="{ row }">
          <div class="flex gap-3">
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
              v-else
              data-testid="product-placeholder"
              class="flex size-10.5 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
            >
              <ImageIcon
                class="size-5"
                aria-hidden="true"
              />
            </span>
            <div class="flex min-w-0 flex-1 flex-col gap-2">
              <RouterLink
                data-testid="product-link"
                class="line-clamp-2 block rounded-sm font-semibold break-words text-heading hover:text-interface"
                :to="{ name: 'product', params: { id: row.id } }"
              >
                {{ row.name }}
              </RouterLink>
              <div class="flex flex-wrap items-center gap-2">
                <Badge
                  data-testid="product-status"
                  :variant="row.status === 'published' ? 'success' : 'warning'"
                >
                  {{ statusLabels[row.status] }}
                </Badge>
                <Badge
                  data-testid="product-availability"
                  :variant="row.purchasable ? 'success' : 'danger'"
                >
                  {{ row.purchasable ? "Dostępny" : "Niedostępny" }}
                </Badge>
              </div>
              <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                <span
                  data-testid="product-price"
                  class="font-semibold whitespace-nowrap tabular-nums"
                >{{ row.price ? formatMoneyRange(row.price.from, row.price.to, "PLN") : "—" }}</span>
                <span class="min-w-0 text-xs text-muted-foreground wrap-anywhere">Kod: <span data-testid="product-code">{{ row.code }}</span></span>
              </div>
              <RowActions
                :name="row.name"
                :actions="actionsOf(row)"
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
          >
            <template
              v-if="canAdd"
              #action
            >
              <Button as-child>
                <RouterLink
                  data-testid="empty-add-product"
                  :to="{ name: 'product-new' }"
                >
                  <Plus aria-hidden="true" />
                  Dodaj produkt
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
          :total="total"
          @previous="list.goPrevious"
          @next="list.goNext"
        />
      </div>
    </Card>
  </div>
</template>
