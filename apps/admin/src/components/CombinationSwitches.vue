<script setup lang="ts">
import { useId } from "vue";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";

/**
 * The switches that say what a promotion or a discount code combines with (spec PROMOTIONS-2, R5): one labelled switch
 * per kind, in a group with a name. `values` is the form data, `keys` the flags shown (the kind the object itself
 * belongs to is left out by the caller); a change goes up as `change(key, value)`.
 */
defineProps<{
  legend: string;
  hint?: string;
  options: { key: string; label: string }[];
  values: Record<string, boolean>;
  disabled: boolean;
}>();

const emit = defineEmits<{ change: [key: string, value: boolean] }>();

const base = useId();
const hintId = useId();
</script>

<template>
  <div
    role="group"
    :aria-labelledby="`${base}-legend`"
    :aria-describedby="hint ? hintId : undefined"
    class="flex flex-col gap-3"
  >
    <span
      :id="`${base}-legend`"
      class="text-sm leading-none font-medium"
    >{{ legend }}</span>
    <p
      v-if="hint"
      :id="hintId"
      class="text-sm text-muted-foreground"
    >
      {{ hint }}
    </p>
    <div
      v-for="option in options"
      :key="option.key"
      class="flex items-center gap-3"
    >
      <Switch
        :id="`${base}-${option.key}`"
        :model-value="values[option.key]"
        :data-testid="`combines-${option.key}`"
        :disabled="disabled"
        @update:model-value="(value: boolean | 'indeterminate') => emit('change', option.key, value === true)"
      />
      <Label :for="`${base}-${option.key}`">
        {{ option.label }}
      </Label>
    </div>
  </div>
</template>
