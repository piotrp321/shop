<script setup lang="ts">
import { Search } from "lucide-vue-next";
import { useId } from "vue";
import CategoryCombobox from "@/components/CategoryCombobox.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { SelectItem } from "@/components/ui/select";
import type { CategoryTreeNode } from "@/composables/useCategoryTree";
import BrandFilter from "./BrandFilter.vue";
import { AVAILABILITY_FILTERS, labelOf, STATUS_FILTERS } from "./filterOptions";
import PriceRangeFilter from "./PriceRangeFilter.vue";
import { MAX_SEARCH_LENGTH, type ProductStatus, type useProductList } from "./useProductList";

/**
 * The filter panel of the product grid (the left column of Paces, an offcanvas below `lg`): the search, the category, the
 * brands, the price, the availability and the status, one section each under a dashed line. There are no counts beside
 * the choices (they would need an aggregation per filter). It changes the same state as the toolbar of the table.
 */
const props = defineProps<{ list: ReturnType<typeof useProductList>; categories: CategoryTreeNode[] }>();

const { search, searchHint, query, filtered } = props.list;
defineEmits<{ clear: [] }>();
const searchId = useId();
const SECTION = "border-b border-dashed border-separator p-5 last:border-b-0";
</script>

<template>
  <div
    data-testid="filter-panel"
    class="flex flex-col"
  >
    <div :class="SECTION">
      <Label
        :for="searchId"
        class="sr-only"
      >Szukaj po nazwie albo kodzie produktu</Label>
      <div class="relative">
        <Search
          class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden="true"
        />
        <Input
          :id="searchId"
          v-model="search"
          type="search"
          data-testid="panel-search"
          class="pl-10"
          :maxlength="MAX_SEARCH_LENGTH"
          placeholder="Szukaj po nazwie albo kodzie"
        />
      </div>
      <p
        role="status"
        class="mt-1 text-xs text-muted-foreground empty:hidden"
      >
        {{ searchHint }}
      </p>
    </div>
    <div :class="SECTION">
      <h3 class="mb-3 text-sm font-semibold text-heading">
        Kategoria
      </h3>
      <CategoryCombobox
        data-testid="panel-category"
        label="Kategoria"
        hide-label
        placeholder="Wszystkie kategorie"
        :nodes="categories"
        :model-value="query.category"
        deselectable
        :disabled="categories.length === 0"
        @update:model-value="list.selectCategory(($event as string | null) ?? null)"
      />
    </div>
    <div :class="SECTION">
      <BrandFilter
        inline
        :brands="query.brand ?? []"
        @change="list.selectBrands($event)"
      />
    </div>
    <div :class="SECTION">
      <PriceRangeFilter
        inline
        :min="query.priceMin"
        :max="query.priceMax"
        @apply="list.selectPrice($event.min, $event.max)"
      />
    </div>
    <div :class="SECTION">
      <h3 class="mb-3 text-sm font-semibold text-heading">
        Dostępność
      </h3>
      <ListSelect
        label="Dostępność"
        :model-value="query.availability ?? 'all'"
        :value-text="labelOf(AVAILABILITY_FILTERS, query.availability)"
        testid="panel-availability"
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
    </div>
    <div :class="SECTION">
      <h3 class="mb-3 text-sm font-semibold text-heading">
        Status
      </h3>
      <ListSelect
        label="Status"
        :model-value="query.status ?? 'all'"
        :value-text="labelOf(STATUS_FILTERS, query.status)"
        testid="panel-status"
        @update:model-value="list.selectStatus(($event === 'draft' || $event === 'published' ? $event : null) as ProductStatus | null)"
      >
        <SelectItem
          v-for="option in STATUS_FILTERS"
          :key="option.value"
          :value="option.value"
        >
          {{ option.label }}
        </SelectItem>
      </ListSelect>
    </div>
    <div :class="SECTION">
      <h3 class="mb-3 text-sm font-semibold text-heading">
        Sortuj
      </h3>
      <ListSelect
        label="Sortuj"
        :model-value="query.sort"
        :value-text="list.sortOptions.find((option) => option.value === query.sort)?.label ?? ''"
        testid="panel-sort"
        @update:model-value="list.setSort"
      >
        <SelectItem
          v-for="option in list.sortOptions"
          :key="option.value"
          :value="option.value"
        >
          {{ option.label }}
        </SelectItem>
      </ListSelect>
    </div>
    <div
      v-if="filtered"
      class="p-5"
    >
      <Button
        type="button"
        variant="outline"
        class="w-full"
        data-testid="clear-filters"
        @click="$emit('clear')"
      >
        Wyczyść filtry
      </Button>
    </div>
  </div>
</template>
