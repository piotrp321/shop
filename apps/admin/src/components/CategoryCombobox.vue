<script lang="ts">
/** The value of the root option (`rootLabel`): not an id of a category, so it cannot be mistaken for one. */
export const ROOT_CATEGORY = "__root__";
</script>

<script setup lang="ts">
import { Check, ChevronDown, X } from "lucide-vue-next";
import type { Component } from "vue";
import { ComboboxInput } from "reka-ui";
import { computed, nextTick, ref, useId } from "vue";
import { Badge } from "@/components/ui/badge";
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
import type { CategoryTreeNode } from "@/composables/useCategoryTree";
import { foldText } from "@/lib/fold";
import { cn } from "@/lib/utils";

/**
 * A category picker over the tree of `useCategoryTree` (docs/features/admin-design/spec.md, „Produkty”): one category
 * (`modelValue` is the category id or null) or several (`multiple`, `modelValue` is a list of ids). The options follow
 * the order of the tree, are indented by their level and are named by the full path („Turystyka › Biwak › Namioty”);
 * typing filters by name and path. The input is the Reka primitive rather than the search field of the ui combobox:
 * the bordered anchor of this field already carries the frame and the focus ring. The input is keyed by the number of
 * options: the primitive reads the name of the selected category once, so a value that arrives before the tree (the
 * address of a list) needs the input made again when the tree is there. A place to move a category to adds `rootLabel`
 * (a first option for the top level, with the value `ROOT_CATEGORY`) and `disabledIds` (categories that cannot be chosen,
 * like the subtree of the category that is moved: shown, marked `aria-disabled`, not selectable).
 */
const props = withDefaults(
  defineProps<{
    /** The tree from `useCategoryTree().nodes`. */
    nodes: CategoryTreeNode[];
    /** The accessible name of the field; also its visible label unless `hideLabel` is set. */
    label: string;
    hideLabel?: boolean;
    /**
     * A list toolbar: the label is visually hidden (it stays the accessible name) and its text is shown as a muted
     * prefix inside the field („Kategoria: ”), like the selects of a toolbar (WCAG 2.5.3: the visible text is a part of the name).
     */
    inlineLabel?: boolean;
    /** With `inlineLabel`: an icon instead of the text prefix (the field then names itself by its placeholder). */
    icon?: Component;
    multiple?: boolean;
    modelValue?: string | string[] | null;
    placeholder?: string;
    disabled?: boolean;
    /**
     * Single mode only: choosing the selected category again clears it (`null`), as a filter is cleared. Reka's combobox
     * sets the chosen value either way, so it is done here; a field whose category is required leaves it off.
     */
    deselectable?: boolean;
    /** The `id` of the input, for an external `aria-describedby` or a label of the form; generated when omitted. */
    id?: string;
    /** A form field with an error: the input gets `aria-invalid`, and `describedBy` (ids of the hint and the error) points it at them. */
    invalid?: boolean;
    describedBy?: string;
    /** Single mode: the label of an extra first option for the top level („Poziom główny”); chosen it gives `ROOT_CATEGORY`. */
    rootLabel?: string;
    /** Ids of the categories that cannot be chosen. */
    disabledIds?: string[];
  }>(),
  {
    hideLabel: false,
    inlineLabel: false,
    icon: undefined,
    multiple: false,
    modelValue: null,
    placeholder: "Szukaj kategorii",
    disabled: false,
    deselectable: false,
    id: undefined,
    invalid: false,
    describedBy: undefined,
    rootLabel: undefined,
    disabledIds: () => [],
  },
);

const emit = defineEmits<{ "update:modelValue": [value: string | string[] | null] }>();

interface CategoryOption {
  id: string;
  name: string;
  path: string;
  depth: number;
}

const PATH_SEPARATOR = " › ";

const options = computed<CategoryOption[]>(() => {
  const flat: CategoryOption[] = props.rootLabel === undefined ? [] : [{ id: ROOT_CATEGORY, name: props.rootLabel, path: props.rootLabel, depth: 0 }];
  const walk = (level: CategoryTreeNode[], parents: string[]) => {
    for (const node of level) {
      const names = [...parents, node.label];
      flat.push({ id: node.key, name: node.label, path: names.join(PATH_SEPARATOR), depth: parents.length });
      walk(node.children, names);
    }
  };
  walk(props.nodes, []);
  return flat;
});

const searchTerm = ref("");

// The path contains the name, so matching the path covers both.
const visibleOptions = computed(() => {
  const term = foldText(searchTerm.value);
  return term === "" ? options.value : options.value.filter((option) => foldText(option.path).includes(term));
});

const nameById = computed(() => new Map(options.value.map((option) => [option.id, option.name])));

const inputId = props.id ?? useId();

const selectedIds = computed(() => (Array.isArray(props.modelValue) ? props.modelValue : []));

// Reka keeps the typed text to itself, so the field follows the input and forgets the text when it is used up.
function onInput(event: Event) {
  searchTerm.value = (event.target as HTMLInputElement).value;
}

// Whether the list is open: reka sets `aria-activedescendant` from the highlighted option, which stays set after the
// list is closed or filtered down to nothing, when its options are removed from the DOM.
const listOpen = ref(false);
// An empty object leaves the attribute to reka; with the list closed or without options the key is present and
// undefined, so it is removed. Disabled options cannot be highlighted, so a list of only those has no active option.
const hasHighlightableOption = computed(() => visibleOptions.value.some((option) => !props.disabledIds.includes(option.id)));
const activeDescendantWhenClosed = computed(() => (listOpen.value && hasHighlightableOption.value ? {} : { "aria-activedescendant": undefined }));

function onOpenChange(open: boolean) {
  listOpen.value = open;
  // Only closing forgets the text: a pasted text arrives while the list is still closed and is what opens it.
  if (!open) {
    searchTerm.value = "";
  }
}

// A mouse press on an option would move the focus to the option (`tabindex="-1"`) and, as the list closes, to the page;
// in single mode it is kept in the field, so typing goes on and a window around the field keeps the focus.
function keepFocusInField(event: MouseEvent) {
  if (!props.multiple) event.preventDefault();
}

function onUpdate(value: unknown) {
  searchTerm.value = "";
  if (props.deselectable && !props.multiple && value === props.modelValue) {
    emit("update:modelValue", null);
    return;
  }
  // Reka reports a cleared single selection as undefined; the contract is null.
  emit("update:modelValue", (value ?? null) as string | string[] | null);
}

const root = ref<HTMLElement | null>(null);

// The removed chip takes the focus with it: it goes to the removal button of the next chip, the previous one when
// the last chip was removed, and to the input when none is left.
async function remove(id: string) {
  const index = selectedIds.value.indexOf(id);
  const remaining = selectedIds.value.filter((selected) => selected !== id);
  emit("update:modelValue", remaining);
  const neighbour = remaining[index] ?? remaining[index - 1];
  await nextTick();
  const button = neighbour === undefined ? null : [...(root.value?.querySelectorAll<HTMLElement>("[data-chip-remove]") ?? [])].find((element) => element.dataset.chipRemove === neighbour);
  (button ?? root.value?.querySelector<HTMLElement>(`[id='${inputId}']`))?.focus();
}
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-1.5"
  >
    <Label
      :for="inputId"
      :class="hideLabel || inlineLabel ? 'sr-only' : undefined"
    >
      {{ label }}
    </Label>
    <Combobox
      :model-value="modelValue"
      :multiple="multiple"
      :disabled="disabled"
      :open-on-click="true"
      :ignore-filter="true"
      @update:model-value="onUpdate"
      @update:open="onOpenChange"
    >
      <ComboboxAnchor
        :class="
          cn(
            'flex min-h-9.25 flex-wrap items-center gap-1.5 rounded-md border border-input-border bg-card px-3 py-1 has-[input:focus-visible]:outline-2 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-ring',
            disabled && 'opacity-50',
          )
        "
      >
        <template v-if="multiple">
          <Badge
            v-for="selectedId in selectedIds"
            :key="selectedId"
            variant="secondary"
            class="gap-1 pr-0.5"
          >
            {{ nameById.get(selectedId) ?? selectedId }}
            <button
              type="button"
              class="inline-flex size-6 items-center justify-center rounded-sm hover:bg-separator disabled:pointer-events-none"
              :aria-label="`Usuń: ${nameById.get(selectedId) ?? selectedId}`"
              :data-chip-remove="selectedId"
              :disabled="disabled"
              @click="remove(selectedId)"
            >
              <X
                class="size-3"
                aria-hidden="true"
              />
            </button>
          </Badge>
        </template>
        <component
          :is="icon"
          v-if="inlineLabel && icon"
          class="size-4 shrink-0 text-muted-foreground"
          aria-hidden="true"
        />
        <span
          v-else-if="inlineLabel"
          class="shrink-0 text-sm text-muted-foreground"
          aria-hidden="true"
        >{{ label }}:</span>
        <ComboboxInput
          :id="inputId"
          :key="options.length"
          :aria-invalid="invalid ? 'true' : undefined"
          :aria-describedby="describedBy"
          :placeholder="placeholder"
          :display-value="(value: unknown) => (multiple ? '' : (nameById.get(String(value)) ?? ''))"
          class="min-w-16 flex-1 bg-transparent py-1 text-sm text-foreground placeholder:text-muted-foreground focus-visible:outline-none disabled:cursor-not-allowed"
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
            Brak pasujących kategorii.
          </ComboboxEmpty>
          <ComboboxItem
            v-for="option in visibleOptions"
            :key="option.id"
            :value="option.id"
            :disabled="disabledIds.includes(option.id)"
            :aria-disabled="disabledIds.includes(option.id) ? 'true' : undefined"
            :aria-label="option.path"
            :data-depth="option.depth"
            :style="{ paddingLeft: `${0.5 + option.depth * 1.25}rem` }"
            @mousedown="keepFocusInField"
          >
            <span>{{ option.name }}</span>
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
