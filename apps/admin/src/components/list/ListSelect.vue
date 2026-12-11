<script setup lang="ts">
import type { HTMLAttributes } from "vue";
import { useId } from "vue";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectTrigger, SelectValue } from "@/components/ui/select";
import { cn } from "@/lib/utils";

/**
 * A select of a list toolbar (docs/features/admin-design/spec.md, „Wzorzec wyglądu”): the name of the filter is shown
 * inside the field before its value („Status: Wszystkie”), so the field says what it filters without a label above it
 * (WCAG 3.3.2). `label` is the accessible name (a visually hidden `<label>`); `prefix`, the visible name, is a part of it
 * (WCAG 2.5.3) and is the label itself when not given. The options are the default slot (`SelectItem`s).
 */
const props = withDefaults(
  defineProps<{
    label: string;
    prefix?: string;
    modelValue?: string;
    /** The text of the chosen value. */
    valueText: string;
    testid?: string;
    describedBy?: string;
    disabled?: boolean;
    class?: HTMLAttributes["class"];
  }>(),
  { prefix: undefined, modelValue: undefined, testid: undefined, describedBy: undefined, disabled: false, class: undefined },
);
const emit = defineEmits<{ "update:modelValue": [value: string] }>();
const id = useId();
</script>

<template>
  <div :class="cn('min-w-0', props.class)">
    <Label
      :for="id"
      class="sr-only"
    >
      {{ label }}
    </Label>
    <Select
      :model-value="modelValue"
      :disabled="disabled"
      @update:model-value="emit('update:modelValue', String($event))"
    >
      <SelectTrigger
        :id="id"
        :data-testid="testid"
        :aria-describedby="describedBy"
        class="w-full"
      >
        <SelectValue>
          <span class="truncate"><span class="text-muted-foreground">{{ prefix ?? label }}:</span> <span data-slot="list-select-value">{{ valueText }}</span></span>
        </SelectValue>
      </SelectTrigger>
      <SelectContent>
        <slot />
      </SelectContent>
    </Select>
  </div>
</template>
