<script setup lang="ts">
import { cn } from "@/lib/utils";

/**
 * The mark of Worf: the sign (three bars rising from left to right, like shelves of a growing warehouse) and the word.
 * The sign is decorative, the word names the mark. `inverted` is for the dark sidebar (a sky and white sign, a light
 * word); `compact` shows the sign alone (the collapsed sidebar), with the word kept for screen readers. The same sign
 * with fixed colors is the favicon, `public/favicon.svg`.
 */
defineProps<{ inverted?: boolean; compact?: boolean }>();
</script>

<template>
  <span class="inline-flex items-center gap-2.5">
    <svg
      viewBox="3 4 24 25"
      aria-hidden="true"
      focusable="false"
      class="h-7 w-auto shrink-0"
    >
      <polygon
        points="3,23 9,20 9,29 3,29"
        :class="inverted ? 'fill-logo-inverse-shade' : 'fill-logo-shade'"
      />
      <polygon
        points="12,17 18,13 18,29 12,29"
        :class="inverted ? 'fill-logo-inverse' : 'fill-logo'"
      />
      <polygon
        points="21,9 27,4 27,29 21,29"
        :class="inverted ? 'fill-logo-inverse' : 'fill-logo'"
      />
    </svg>
    <span :class="cn('text-3xl leading-none font-bold tracking-tight', inverted ? 'text-sidebar-active' : 'text-heading', compact && 'sr-only')">Worf</span>
  </span>
</template>
