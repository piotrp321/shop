<script setup lang="ts">
import { computed } from "vue";

/**
 * The avatar of a customer as the initials avatars of Paces (a coloured circle with the bold white initials): the first
 * letters of the first two words of the name, a colour of four picked by the id, so that one customer keeps one colour.
 * Decorative: the name stands next to it. A removed name has no initials, so the circle is empty.
 */
const { name, customerId, size = "size-8 text-sm" } = defineProps<{ name: string; customerId: string; size?: string }>();

const COLOURS = ["bg-primary", "bg-status-info", "bg-status-success", "bg-status-warning"];

const initials = computed(() =>
  name
    .trim()
    .split(/\s+/u)
    .slice(0, 2)
    .map((word) => [...word][0] ?? "")
    .join("")
    .toLocaleUpperCase("pl"),
);
const colour = computed(() => COLOURS[[...customerId].reduce((sum, character) => sum + (character.codePointAt(0) ?? 0), 0) % COLOURS.length]);
</script>

<template>
  <span
    data-testid="customer-avatar"
    aria-hidden="true"
    :class="[size, colour, 'flex shrink-0 items-center justify-center rounded-full font-bold text-primary-foreground']"
  >{{ initials }}</span>
</template>
