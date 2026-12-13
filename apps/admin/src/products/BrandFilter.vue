<script setup lang="ts">
import { Award } from "lucide-vue-next";
import { computed } from "vue";
import BrandFields from "./BrandFields.vue";
import FilterPopover from "./FilterPopover.vue";

/** The brand filter (several brands as chips): a popover under „Marka: …” in the toolbar, the same controls under a heading in the panel of the grid (`inline`). */
const props = defineProps<{ brands: string[]; inline?: boolean }>();
defineEmits<{ change: [brands: string[]] }>();

/** „2 marki”, „5 marek”, „12 marek”, „22 marki”. */
function brandsText(count: number): string {
  const lastTwo = count % 100;
  const last = count % 10;
  return `${count} ${last >= 2 && last <= 4 && (lastTwo < 12 || lastTwo > 14) ? "marki" : "marek"}`;
}

const valueText = computed(() => (props.brands.length === 0 ? "Wszystkie" : props.brands.length === 1 ? props.brands[0]! : brandsText(props.brands.length)));
</script>

<template>
  <div
    v-if="inline"
    data-testid="brand-filter-inline"
  >
    <h3 class="mb-3 text-sm font-semibold text-heading">
      Marka
    </h3>
    <BrandFields
      :brands="brands"
      @change="$emit('change', $event)"
    />
  </div>
  <FilterPopover
    v-else
    label="Marka"
    :icon="Award"
    :empty="brands.length === 0"
    :value-text="valueText"
    testid="brand-filter"
  >
    <BrandFields
      :brands="brands"
      @change="$emit('change', $event)"
    />
  </FilterPopover>
</template>
