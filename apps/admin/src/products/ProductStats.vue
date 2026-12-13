<script setup lang="ts">
import { ImageOff, Package, PackageX } from "lucide-vue-next";
import { computed } from "vue";
import StatCard from "@/components/StatCard.vue";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { formatCount } from "@/dashboard/todo";
import type { useProductStats } from "./useProductStats";

/**
 * The cards over the product list (docs/features/admin-products): products (an estimate from the statistics of the
 * database, said so), products without images and variants without stock (variants, never counted as products). A card
 * whose number the role does not get is not shown and the row has as many columns as it has cards. The state of the
 * numbers is their own: loading is a row of skeletons, an error a line with „Spróbuj ponownie”; the table never waits.
 */
const props = defineProps<{ stats: ReturnType<typeof useProductStats> }>();

const number = new Intl.NumberFormat("pl-PL");

const catalog = computed(() => props.stats.data.value?.catalog ?? null);
const queues = computed(() => props.stats.data.value?.queues ?? null);

const products = computed(() => {
  if (catalog.value === null) {
    return null;
  }
  return catalog.value.productCount === null ? "—" : `≈ ${number.format(catalog.value.productCount.value)}`;
});
const withoutImages = computed(() => (queues.value?.productsWithoutImages ? formatCount(queues.value.productsWithoutImages) : null));
const outOfStock = computed(() => (queues.value?.outOfStockVariants ? formatCount(queues.value.outOfStockVariants) : null));
const lowStock = computed(() => (queues.value?.lowStockVariants ? formatCount(queues.value.lowStockVariants) : null));

const visible = computed(() => [products.value, withoutImages.value, outOfStock.value].filter((value) => value !== null).length);
// Whole class names, so that Tailwind finds them.
const COLUMNS = ["", "lg:grid-cols-1", "lg:grid-cols-2", "lg:grid-cols-3"] as const;
</script>

<template>
  <section
    aria-label="Statystyki katalogu"
    data-testid="product-stats"
  >
    <div
      v-if="stats.loading.value"
      data-testid="stats-loading"
      class="grid grid-cols-1 gap-2.5 md:grid-cols-2 lg:grid-cols-3"
    >
      <Skeleton
        v-for="index in 3"
        :key="index"
        class="h-32 rounded-lg"
      />
    </div>
    <div
      v-else-if="stats.error.value"
      role="alert"
      data-testid="stats-error"
      class="flex flex-wrap items-center gap-3 rounded-lg border border-destructive bg-card px-4 py-3 text-sm text-destructive"
    >
      <span>{{ stats.error.value }}</span>
      <Button
        type="button"
        variant="outline"
        size="sm"
        data-testid="stats-retry"
        @click="stats.retry"
      >
        Spróbuj ponownie
      </Button>
    </div>
    <div
      v-else
      :class="['grid grid-cols-1 gap-2.5 md:grid-cols-2', COLUMNS[visible]]"
    >
      <StatCard
        title="Produkty"
        :icon="Package"
        tone="blue"
        :value="products"
        caption="szacunek"
        hint="Szacunek ze statystyk bazy"
        :footer="catalog ? { label: 'Kategorie', value: number.format(catalog.categoryCount), to: { path: '/categories' }, testId: 'stat-categories' } : undefined"
      />
      <StatCard
        title="Bez zdjęć"
        :icon="ImageOff"
        tone="violet"
        :value="withoutImages"
        :footer="{ label: 'Pokaż na liście', to: { name: 'products', query: { images: 'none' } }, testId: 'stat-images-link' }"
      />
      <StatCard
        title="Warianty bez stanu"
        :icon="PackageX"
        tone="green"
        :value="outOfStock"
        hint="Liczba wariantów, nie produktów"
        :footer="
          lowStock === null
            ? { label: 'Pokaż stany', to: { path: '/inventory', query: { level: 'out_of_stock' } }, testId: 'stat-low-stock' }
            : { label: 'Warianty z niskim stanem', value: lowStock, to: { path: '/inventory', query: { level: 'low_stock' } }, testId: 'stat-low-stock' }
        "
      />
    </div>
  </section>
</template>
