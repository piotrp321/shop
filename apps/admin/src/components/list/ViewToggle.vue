<script setup lang="ts">
import { LayoutGrid, ListChecks } from "lucide-vue-next";
import { cn } from "@/lib/utils";

export type ListView = "list" | "grid";

/**
 * The switch between the table and the grid of a list (the two square buttons of Paces, 37 px): the active one is
 * navy with a white icon, the other a pale navy that fills on hover. Both are buttons with `aria-pressed`; the view
 * keeps the choice (it lives in the address).
 */
defineProps<{ view: ListView }>();
defineEmits<{ "update:view": [view: ListView] }>();

const BUTTON = "inline-flex size-9.25 items-center justify-center rounded-lg transition-colors";
const ACTIVE = "bg-primary text-primary-foreground hover:bg-primary-hover";
const INACTIVE = "bg-primary/10 text-primary hover:bg-primary hover:text-primary-foreground";
</script>

<template>
  <div
    role="group"
    aria-label="Widok listy"
    class="flex items-center gap-1.25"
  >
    <button
      type="button"
      data-testid="view-grid"
      aria-label="Siatka"
      :aria-pressed="view === 'grid'"
      :class="cn(BUTTON, view === 'grid' ? ACTIVE : INACTIVE)"
      @click="$emit('update:view', 'grid')"
    >
      <LayoutGrid
        class="size-4.5"
        aria-hidden="true"
      />
    </button>
    <button
      type="button"
      data-testid="view-list"
      aria-label="Tabela"
      :aria-pressed="view === 'list'"
      :class="cn(BUTTON, view === 'list' ? ACTIVE : INACTIVE)"
      @click="$emit('update:view', 'list')"
    >
      <ListChecks
        class="size-4.5"
        aria-hidden="true"
      />
    </button>
  </div>
</template>
