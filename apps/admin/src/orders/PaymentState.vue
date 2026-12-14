<script setup lang="ts">
import { computed } from "vue";
import { type PaymentState, paymentStateLabel, STATUS_TEXT } from "./format";

/** The payment state of an order as in the orders table of Paces: a dot and the text in the colour of the state. */
const props = defineProps<{ state: PaymentState }>();

const shown = computed(() => paymentStateLabel(props.state));
</script>

<template>
  <span :class="['inline-flex items-center gap-1.5 font-semibold whitespace-nowrap', STATUS_TEXT[shown.variant]]">
    <span
      class="size-2 shrink-0 rounded-full bg-current"
      aria-hidden="true"
    />
    {{ shown.label }}
  </span>
</template>
