<script setup lang="ts">
import { ChevronDown } from "lucide-vue-next";
import type { Component } from "vue";
import { Button } from "@/components/ui/button";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";

export interface ListMenuOption {
  value: string;
  label: string;
  testid?: string;
}

/**
 * A button of a list toolbar that opens a menu (the dropdowns of the pattern: „Eksportuj ▾”, a filter „Wszystkie ▾”):
 * the secondary button with an optional icon, its text and a chevron; the menu opens under it, at its start or `end`
 * edge, and picking an option emits `select` with its value. The trigger keeps the light background while the menu is
 * open; the focus comes back to it when the menu closes. `label` is the accessible name when the text alone does not say
 * what the button does.
 */
withDefaults(
  defineProps<{
    text: string;
    options: ListMenuOption[];
    label?: string;
    icon?: Component;
    align?: "start" | "end";
    testid?: string;
    /** The request the menu started runs: the button says it is off but keeps the focus (the view ignores a second pick). */
    busy?: boolean;
  }>(),
  { label: undefined, icon: undefined, align: "start", testid: undefined, busy: false },
);
const emit = defineEmits<{ select: [value: string] }>();
</script>

<template>
  <DropdownMenu :modal="false">
    <DropdownMenuTrigger as-child>
      <Button
        type="button"
        variant="outline"
        :aria-label="label"
        :aria-disabled="busy ? 'true' : undefined"
        :data-testid="testid"
        class="data-[state=open]:bg-background data-[state=open]:text-heading"
      >
        <component
          :is="icon"
          v-if="icon"
          aria-hidden="true"
        />
        {{ text }}
        <ChevronDown aria-hidden="true" />
      </Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent
      :align="align"
      class="min-w-40 p-1.5"
    >
      <DropdownMenuItem
        v-for="option in options"
        :key="option.value"
        :data-testid="option.testid"
        class="px-3.5 py-1.75"
        @select="emit('select', option.value)"
      >
        {{ option.label }}
      </DropdownMenuItem>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
