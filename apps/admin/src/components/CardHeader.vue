<script setup lang="ts">
import { ref, useId } from "vue";

/**
 * The header of a card (docs/features/admin-design/spec.md, „Wzorzec wyglądu”): the title (16 px, 600) with an optional
 * muted description under it, the actions of the card on the right (slot `actions`) and a dashed line under it. `as`
 * is the level of the heading, `id` the id of the heading (generated when not given). The heading can take the focus (`focus()`, `heading`), for an action that removed the
 * button it was started with; `id` names the card (`aria-labelledby`).
 */
const props = withDefaults(defineProps<{ title: string; description?: string; as?: "h2" | "h3"; id?: string }>(), {
  description: undefined,
  as: "h2",
  id: undefined,
});

const id = props.id ?? useId();
const heading = ref<HTMLElement | null>(null);
defineExpose({ id, heading, focus: () => heading.value?.focus() });
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-dashed border-separator px-5 py-3.75">
    <div class="flex min-w-0 flex-col gap-0.5">
      <component
        :is="as"
        :id="id"
        ref="heading"
        tabindex="-1"
        class="text-base font-semibold break-words text-heading focus:outline-none"
      >
        {{ title }}
      </component>
      <p
        v-if="description"
        class="text-xs text-muted-foreground"
      >
        {{ description }}
      </p>
    </div>
    <div
      v-if="$slots.actions"
      class="flex flex-wrap items-center gap-2"
    >
      <slot name="actions" />
    </div>
  </div>
</template>
