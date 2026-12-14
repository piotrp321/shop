<script setup lang="ts">
import { computed } from "vue";
import { type PaymentState, paymentStateLabel } from "./format";

/** The payment state of an order as in the orders table of Paces: a dot and the text in the colour of the state. */
const props = defineProps<{ state: PaymentState }>();

const shown = computed(() => paymentStateLabel(props.state));
// Whole class names, so that Tailwind finds them.
const COLORS = {
  success: "text-status-success",
  warning: "text-status-warning",
  danger: "text-status-danger",
  info: "text-status-info",
  neutral: "text-status-neutral",
} as const;
</script>

<template>
  <span :class="['inline-flex items-center gap-1.5 font-semibold whitespace-nowrap', COLORS[shown.variant]]">
    <span
      class="size-2 shrink-0 rounded-full bg-current"
      aria-hidden="true"
    />
    {{ shown.label }}
  </span>
</template>
