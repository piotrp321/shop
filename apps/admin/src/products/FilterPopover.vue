<script setup lang="ts">
import { ChevronDown } from "lucide-vue-next";
import { computed, ref, type Component } from "vue";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";

/**
 * A filter of a list toolbar whose value needs more than a choice from a list (a price range, brands): a field that looks
 * like the selects of the toolbar (the icon and the bare name, the value once set), and the controls of the filter in a popover under it. The name of the
 * filter is the visible prefix and a part of the accessible name (WCAG 2.5.3). The slot gets `close`.
 */
const props = defineProps<{ label: string; valueText: string; icon?: Component; empty?: boolean; testid?: string }>();

// The bare name while no value is set; a value alone is not the visible name, so the accessible name says both (WCAG 2.5.3).
const name = computed(() => (props.empty ? undefined : `${props.label}: ${props.valueText}`));

const open = ref(false);
</script>

<template>
  <Popover v-model:open="open">
    <PopoverTrigger as-child>
      <button
        type="button"
        :data-testid="testid"
        :aria-label="name"
        class="flex h-9.25 w-full min-w-0 items-center justify-between gap-2 rounded-md border border-input bg-card px-3 py-2 text-sm text-foreground transition-colors"
      >
        <span class="flex min-w-0 items-center gap-2">
          <component
            :is="icon"
            v-if="icon"
            class="size-4 shrink-0 text-muted-foreground"
            aria-hidden="true"
          />
          <span class="truncate">{{ empty ? label : valueText }}</span>
        </span>
        <ChevronDown
          class="size-4 shrink-0 text-muted-foreground"
          aria-hidden="true"
        />
      </button>
    </PopoverTrigger>
    <PopoverContent>
      <slot :close="() => (open = false)" />
    </PopoverContent>
  </Popover>
</template>
