<script setup lang="ts" generic="T extends string">
/**
 * The switch of a card of the report, drawn like the tabs of the header of a card of the reference template („Sales
 * Report”: the chosen one underlined in the interface colour). The buttons change only what the card shows, so they are
 * toggle buttons (`aria-pressed`) in a named group, not tabs.
 */
defineProps<{ label: string; options: { value: T; label: string }[]; testid?: string }>();
const model = defineModel<T>({ required: true });
</script>

<template>
  <div
    role="group"
    :aria-label="label"
    :data-testid="testid"
    class="flex"
  >
    <button
      v-for="option in options"
      :key="option.value"
      type="button"
      :aria-pressed="model === option.value"
      class="-mb-px border-b-2 px-3 py-1.5 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
      :class="model === option.value ? 'border-interface text-interface' : 'border-transparent text-muted-foreground hover:text-interface'"
      @click="model = option.value"
    >
      {{ option.label }}
    </button>
  </div>
</template>
