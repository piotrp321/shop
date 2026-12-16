<script setup lang="ts">
import { formatDate, formatTime } from "@/prices/format";

/**
 * A moment in a list cell as the date column of Paces: the day on the first line and the time under it in `small`
 * (0.85 em, `muted-foreground`), both in Polish time. `testid` names the `<time>`.
 */
defineProps<{ moment: string; testid?: string }>();
</script>

<template>
  <time
    :data-testid="testid"
    :datetime="moment"
    class="flex flex-col whitespace-nowrap"
  >
    <span>{{ formatDate(moment) }}</span>
    <small class="text-small text-muted-foreground">{{ formatTime(moment) }}</small>
  </time>
</template>
