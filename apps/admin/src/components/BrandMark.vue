<script setup lang="ts">
import { cn } from "@/lib/utils";

/**
 * The mark of Worf: an orange diamond and the word. `inverted` is for the dark sidebar (white word); `compact` shows the
 * diamond alone (the collapsed sidebar), with the word kept for screen readers.
 */
defineProps<{ inverted?: boolean; compact?: boolean }>();
</script>

<template>
  <span class="inline-flex items-center gap-3">
    <span
      class="size-2.5 rotate-45 bg-brand"
      aria-hidden="true"
    />
    <span :class="cn('text-3xl leading-none font-bold tracking-tight', inverted ? 'text-sidebar-active' : 'text-heading', compact && 'sr-only')">Worf</span>
  </span>
</template>
