<script setup lang="ts">
import { computed, ref, useId } from "vue";
import CardHeader from "./CardHeader.vue";

/**
 * A card of a form with a title (docs/features/admin-design/spec.md, „Standard formularza i okien”): the header of a card
 * (`CardHeader`, with the slot `actions` on the right) and the fields under it. The heading is the target of the focus
 * when an action removed the button it was started with („Status”, „Zdjęcia”, „Warianty”), so it has `tabindex="-1"`;
 * `heading` is the element, for `ConfirmDialog` (`fallback-focus`), and `focusHeading()` moves the focus.
 */
defineProps<{ title: string; description?: string }>();

const headingId = useId();
const header = ref<InstanceType<typeof CardHeader> | null>(null);
const heading = computed(() => header.value?.heading ?? null);
defineExpose({ heading, focusHeading: () => header.value?.focus() });
</script>

<template>
  <section
    :aria-labelledby="headingId"
    class="flex flex-col rounded-lg bg-card text-card-foreground"
  >
    <CardHeader
      :id="headingId"
      ref="header"
      :title="title"
      :description="description"
    >
      <template
        v-if="$slots.actions"
        #actions
      >
        <slot name="actions" />
      </template>
    </CardHeader>
    <div class="flex flex-col gap-4 p-5">
      <slot />
    </div>
  </section>
</template>
