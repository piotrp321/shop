<script setup lang="ts">
/**
 * The button that collapses the sidebar to icons and pins it open again: a ring, with a dot inside while the sidebar is
 * pinned open (docs/features/admin-design/spec.md, „Sidebar zwijany”). The target is 24 px (WCAG 2.5.8).
 */
defineProps<{ collapsed: boolean }>();
defineEmits<{ toggle: [] }>();
</script>

<template>
  <button
    type="button"
    data-testid="sidebar-toggle"
    class="flex size-6 shrink-0 items-center justify-center rounded-full text-sidebar-foreground transition-colors hover:text-sidebar-active"
    aria-label="Zwiń menu"
    :aria-pressed="collapsed"
    @click="$emit('toggle')"
  >
    <span
      class="flex size-5 items-center justify-center rounded-full border-2 border-current"
      aria-hidden="true"
    >
      <span
        v-if="!collapsed"
        class="size-2 rounded-full bg-current"
      />
    </span>
  </button>
</template>
