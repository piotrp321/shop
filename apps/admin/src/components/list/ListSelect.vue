<script setup lang="ts">
import type { Component, HTMLAttributes } from "vue";
import { computed, useId } from "vue";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectTrigger, SelectValue } from "@/components/ui/select";
import { cn } from "@/lib/utils";

/**
 * A select of a list toolbar (docs/features/admin-design/spec.md, „Wzorzec wyglądu”): the name of the filter is shown
 * inside the field before its value („Status: Wszystkie”), so the field says what it filters without a label above it
 * (WCAG 3.3.2). `label` is the accessible name (a visually hidden `<label>`); `prefix`, the visible name, is a part of it
 * (WCAG 2.5.3) and is the label itself when not given. The options are the default slot (`SelectItem`s).
 *
 * The compact look of the filters of Paces: `icon` and `emptyValue` show the bare name of the filter with the icon while
 * the value is `emptyValue` and the chosen value alone otherwise (the accessible name then says „Nazwa: wartość”);
 * `valueOnly` shows just the value (the page size).
 */
const props = withDefaults(
  defineProps<{
    label: string;
    prefix?: string;
    modelValue?: string;
    /** The text of the chosen value. */
    valueText: string;
    icon?: Component;
    /** The value that means „no filter”: the field shows the name of the filter only. */
    emptyValue?: string;
    valueOnly?: boolean;
    testid?: string;
    describedBy?: string;
    disabled?: boolean;
    class?: HTMLAttributes["class"];
  }>(),
  { prefix: undefined, icon: undefined, emptyValue: undefined, valueOnly: false, modelValue: undefined, testid: undefined, describedBy: undefined, disabled: false, class: undefined },
);
const emit = defineEmits<{ "update:modelValue": [value: string] }>();
const id = useId();
const compact = computed(() => props.icon !== undefined || props.valueOnly);
const isEmpty = computed(() => props.emptyValue !== undefined && props.modelValue === props.emptyValue);
// A chosen value alone is not the visible name of the field, so the name says both (WCAG 2.5.3).
const name = computed(() => (props.icon !== undefined && !isEmpty.value ? `${props.label}: ${props.valueText}` : undefined));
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
        :aria-label="name"
        class="w-full"
      >
        <SelectValue>
          <span
            v-if="compact"
            class="flex min-w-0 items-center gap-2"
          >
            <component
              :is="icon"
              v-if="icon"
              class="size-4 shrink-0 text-muted-foreground"
              aria-hidden="true"
            />
            <span
              class="truncate"
              data-slot="list-select-value"
            >{{ valueOnly ? valueText : isEmpty ? label : valueText }}</span>
          </span>
          <span
            v-else
            class="truncate"
          ><span class="text-muted-foreground">{{ prefix ?? label }}:</span> <span data-slot="list-select-value">{{ valueText }}</span></span>
        </SelectValue>
      </SelectTrigger>
      <SelectContent>
        <slot />
      </SelectContent>
    </Select>
  </div>
</template>
