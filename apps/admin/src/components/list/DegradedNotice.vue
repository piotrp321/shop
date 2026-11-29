<script lang="ts">
export const DEGRADED_MESSAGE = "Wyszukiwarka jest chwilowo niedostępna. Lista jest czytana z bazy danych: może ładować się wolniej i nie pokazywać zmian sprzed chwili.";
</script>

<script setup lang="ts">
/**
 * The note of a list that the API read from the database because the search index could not answer (`degraded`;
 * docs/features/admin-queries/spec.md, D14). The region is always in the page and only its text comes and goes, so a
 * screen reader announces the change (`aria-live="polite"`: it is no error, the list works).
 */
defineProps<{ degraded: boolean }>();
</script>

<template>
  <div
    data-testid="degraded-notice"
    role="status"
    aria-live="polite"
    class="text-sm [&:not(:empty)]:m-4 [&:not(:empty)]:rounded-lg [&:not(:empty)]:bg-status-warning-soft [&:not(:empty)]:px-4 [&:not(:empty)]:py-3 [&:not(:empty)]:text-status-warning"
  >
    <template v-if="degraded">
      {{ DEGRADED_MESSAGE }}
    </template>
  </div>
</template>
