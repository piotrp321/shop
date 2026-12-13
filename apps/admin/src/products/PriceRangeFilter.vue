<script setup lang="ts">
import { Banknote } from "lucide-vue-next";
import { computed } from "vue";
import { formatMoney } from "@/prices/format";
import FilterPopover from "./FilterPopover.vue";
import type { PriceRange } from "./priceRange";
import PriceRangeForm from "./PriceRangeForm.vue";

/**
 * The price filter (the slider of Paces becomes two fields: no new dependency). In the toolbar it is a popover under a
 * field „Cena: …”, in the filter panel of the grid (`inline`) the same fields stand under a heading.
 */
const props = defineProps<{ min: number | null; max: number | null; inline?: boolean }>();
defineEmits<{ apply: [range: PriceRange] }>();

const valueText = computed(() => {
  if (props.min === null && props.max === null) {
    return "Wszystkie";
  }
  const low = props.min === null ? null : formatMoney(props.min, "PLN");
  const high = props.max === null ? null : formatMoney(props.max, "PLN");
  return low !== null && high !== null ? `${low} – ${high}` : low !== null ? `od ${low}` : `do ${high}`;
});
</script>

<template>
  <div
    v-if="inline"
    data-testid="price-filter-inline"
  >
    <h3 class="mb-3 text-sm font-semibold text-heading">
      Cena
    </h3>
    <PriceRangeForm
      :min="min"
      :max="max"
      @apply="$emit('apply', $event)"
    />
  </div>
  <FilterPopover
    v-else
    label="Cena"
    :icon="Banknote"
    :empty="min === null && max === null"
    :value-text="valueText"
    testid="price-filter"
  >
    <template #default="{ close }">
      <PriceRangeForm
        :min="min"
        :max="max"
        @apply="$emit('apply', $event)"
        @done="close"
      />
    </template>
  </FilterPopover>
</template>
