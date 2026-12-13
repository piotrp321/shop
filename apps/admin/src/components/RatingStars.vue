<script setup lang="ts">
import { Star } from "lucide-vue-next";
import { computed } from "vue";

/**
 * Stars of a rating, for display only (the rating pattern of Paces): the average with one decimal fills the five stars by
 * its tenths, so 4.7 is four full stars and a star filled to 70%. The text for a reader is „Ocena 4,7 na 5”.
 */
const props = defineProps<{ average: number }>();

const STARS = [0, 1, 2, 3, 4];
const fills = computed(() => STARS.map((star) => Math.round(Math.min(1, Math.max(0, props.average - star)) * 100)));
const text = computed(() => `Ocena ${props.average.toLocaleString("pl-PL", { minimumFractionDigits: 1, maximumFractionDigits: 1 })} na 5`);
</script>

<template>
  <span
    data-testid="rating-stars"
    class="inline-flex items-center gap-0.5"
  >
    <span
      v-for="star in STARS"
      :key="star"
      class="relative inline-block size-3.5"
      aria-hidden="true"
    >
      <Star class="absolute inset-0 size-3.5 fill-current text-rating-muted" />
      <span
        class="absolute inset-y-0 left-0 overflow-hidden"
        :style="{ width: `${fills[star]}%` }"
      >
        <Star class="size-3.5 max-w-none fill-current text-rating" />
      </span>
    </span>
    <span class="sr-only">{{ text }}</span>
  </span>
</template>
