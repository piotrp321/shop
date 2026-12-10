<script setup lang="ts">
import { Check, ChevronDown } from "lucide-vue-next";
import { ComboboxInput } from "reka-ui";
import { computed, ref, useId } from "vue";
import {
  Combobox,
  ComboboxAnchor,
  ComboboxEmpty,
  ComboboxItem,
  ComboboxItemIndicator,
  ComboboxList,
  ComboboxViewport,
} from "@/components/ui/combobox";
import { Label } from "@/components/ui/label";
import { cn } from "@/lib/utils";
import { warehouseLabel, type Warehouse } from "./warehouses";

/**
 * The required „Magazyn” field of the receipt, correction and return dialogs (docs/features/warehouses/spec.md, P2, P4):
 * one warehouse of `warehouses` (`modelValue` is its id), named „KOD — nazwa”; typing filters by code and name. The
 * option list keeps the order of the API (priority, then code). Built like `CategoryCombobox` (single mode, the focus
 * stays in the field when an option is clicked).
 */
const props = withDefaults(
  defineProps<{
    warehouses: Warehouse[];
    modelValue: string | null;
    label?: string;
    /** A list toolbar: the label is visually hidden (still the accessible name) and shown as a muted prefix inside the field. */
    inlineLabel?: boolean;
    disabled?: boolean;
    id?: string;
    invalid?: boolean;
    describedBy?: string;
  }>(),
  { label: "Magazyn", inlineLabel: false, disabled: false, id: undefined, invalid: false, describedBy: undefined },
);

const emit = defineEmits<{ "update:modelValue": [value: string] }>();

const searchTerm = ref("");
const fold = (text: string) => text.normalize("NFC").trim().toLocaleLowerCase("pl");
const visible = computed(() => {
  const term = fold(searchTerm.value);
  return term === "" ? props.warehouses : props.warehouses.filter((warehouse) => fold(warehouseLabel(warehouse)).includes(term));
});
const labelById = computed(() => new Map(props.warehouses.map((warehouse) => [warehouse.warehouseId, warehouseLabel(warehouse)])));

const inputId = props.id ?? useId();

const listOpen = ref(false);
const activeDescendantWhenClosed = computed(() => (listOpen.value && visible.value.length > 0 ? {} : { "aria-activedescendant": undefined }));

function onOpenChange(open: boolean) {
  listOpen.value = open;
  searchTerm.value = "";
}

function onInput(event: Event) {
  searchTerm.value = (event.target as HTMLInputElement).value;
}

function onUpdate(value: unknown) {
  searchTerm.value = "";
  // A required field: Reka's clearing (undefined) keeps the chosen warehouse.
  if (typeof value === "string") {
    emit("update:modelValue", value);
  }
}

function keepFocusInField(event: MouseEvent) {
  event.preventDefault();
}
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <Label
      :for="inputId"
      :class="inlineLabel ? 'sr-only' : undefined"
    >
      {{ label }}
    </Label>
    <Combobox
      :model-value="modelValue ?? undefined"
      :disabled="disabled"
      :open-on-click="true"
      :ignore-filter="true"
      @update:model-value="onUpdate"
      @update:open="onOpenChange"
    >
      <ComboboxAnchor
        :class="
          cn(
            'flex min-h-9.25 items-center gap-1.5 rounded-md border border-input-border bg-card px-3 py-1 has-[input:focus-visible]:outline-2 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-ring',
            disabled && 'opacity-50',
          )
        "
      >
        <span
          v-if="inlineLabel"
          class="shrink-0 text-sm text-muted-foreground"
          aria-hidden="true"
        >{{ label }}:</span>
        <ComboboxInput
          :id="inputId"
          :key="warehouses.length"
          :aria-invalid="invalid ? 'true' : undefined"
          :aria-describedby="describedBy"
          aria-required="true"
          placeholder="Szukaj magazynu"
          :display-value="(value: unknown) => labelById.get(String(value)) ?? ''"
          class="min-w-24 flex-1 bg-transparent py-1 text-sm text-foreground placeholder:text-muted-foreground focus-visible:outline-none disabled:cursor-not-allowed"
          autocomplete="off"
          v-bind="activeDescendantWhenClosed"
          @input="onInput"
        />
        <ChevronDown
          class="size-4 shrink-0 text-muted-foreground"
          aria-hidden="true"
        />
      </ComboboxAnchor>
      <ComboboxList class="w-(--reka-combobox-trigger-width)">
        <ComboboxViewport class="max-h-72 overflow-y-auto p-1">
          <ComboboxEmpty class="text-muted-foreground">
            Brak pasujących magazynów.
          </ComboboxEmpty>
          <ComboboxItem
            v-for="warehouse in visible"
            :key="warehouse.warehouseId"
            :value="warehouse.warehouseId"
            @mousedown="keepFocusInField"
          >
            <span>{{ warehouseLabel(warehouse) }}</span>
            <ComboboxItemIndicator>
              <Check
                class="size-4"
                aria-hidden="true"
              />
            </ComboboxItemIndicator>
          </ComboboxItem>
        </ComboboxViewport>
      </ComboboxList>
    </Combobox>
  </div>
</template>
