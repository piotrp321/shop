<script setup lang="ts">
import { CalendarDays } from "lucide-vue-next";
import { computed, useId } from "vue";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { SelectItem } from "@/components/ui/select";
import { DAY_PRESETS, type DayPreset } from "@/composables/dayRange";
import ListSelect from "./ListSelect.vue";

/**
 * The filter of days of a list (docs/features/admin-design/spec.md, „Standard listy”): the compact select „Data” with the
 * presets of `useDayPreset`, and for „Własny zakres” the fields „Od” and „Do” with the error of an end before the start.
 * The list owns the days (`useDayRangeFields`, `useDayPreset`); this shows them and says what was chosen.
 */
const props = withDefaults(
  defineProps<{
    preset: DayPreset;
    from: string;
    to: string;
    bounds: { fromMin: string; fromMax: string; toMin: string; toMax: string };
    error: string | null;
    /** The name of the fieldset of the own range, e.g. „Własny zakres dat zamówienia”. */
    legend: string;
    /** Why the days cannot be chosen now (another filter excludes them); null when they can. */
    disabledReason?: string | null;
  }>(),
  { disabledReason: null },
);

const emit = defineEmits<{ "update:preset": [value: DayPreset]; "update:from": [value: string]; "update:to": [value: string] }>();

const ids = { from: useId(), to: useId(), error: useId(), hint: useId() };
const disabled = computed(() => props.disabledReason !== null);
const label = computed(() =>
  props.preset === "all" ? "Data" : props.preset === "custom" ? "Własny zakres" : (DAY_PRESETS.find((option) => option.value === props.preset)?.label ?? "Data"),
);

function select(value: unknown): void {
  const known: DayPreset[] = ["all", "custom", ...DAY_PRESETS.map((option) => option.value)];
  emit("update:preset", known.find((preset) => preset === value) ?? "all");
}
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1.5">
    <ListSelect
      label="Data"
      :icon="CalendarDays"
      empty-value="all"
      :model-value="preset"
      :value-text="label"
      testid="day-filter"
      class="md:w-48"
      :disabled="disabled"
      :described-by="disabled ? ids.hint : undefined"
      @update:model-value="select"
    >
      <SelectItem value="all">
        Wszystkie
      </SelectItem>
      <SelectItem
        v-for="option in DAY_PRESETS"
        :key="option.value"
        :value="option.value"
      >
        {{ option.label }}
      </SelectItem>
      <SelectItem value="custom">
        Własny zakres
      </SelectItem>
    </ListSelect>
    <p
      :id="ids.hint"
      role="status"
      data-testid="range-hint"
      class="max-w-48 text-xs text-muted-foreground empty:hidden"
    >
      {{ disabledReason }}
    </p>
  </div>
  <fieldset
    v-if="preset === 'custom' && !disabled"
    data-testid="custom-range"
    class="flex min-w-0 flex-col gap-1.5"
  >
    <legend class="sr-only">
      {{ legend }}
    </legend>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
      <div class="flex items-center gap-2">
        <Label :for="ids.from">
          Od
        </Label>
        <Input
          :id="ids.from"
          type="date"
          data-testid="range-from"
          class="w-40"
          :model-value="from"
          :min="bounds.fromMin"
          :max="bounds.fromMax"
          @update:model-value="emit('update:from', String($event ?? ''))"
        />
      </div>
      <div class="flex items-center gap-2">
        <Label :for="ids.to">
          Do
        </Label>
        <Input
          :id="ids.to"
          type="date"
          data-testid="range-to"
          class="w-40"
          :model-value="to"
          :min="bounds.toMin"
          :max="bounds.toMax"
          :aria-invalid="error === null ? undefined : 'true'"
          :aria-describedby="error === null ? undefined : ids.error"
          @update:model-value="emit('update:to', String($event ?? ''))"
        />
      </div>
    </div>
    <p
      v-if="error !== null"
      :id="ids.error"
      role="alert"
      data-testid="range-error"
      class="max-w-72 text-xs text-destructive"
    >
      {{ error }}
    </p>
  </fieldset>
</template>
