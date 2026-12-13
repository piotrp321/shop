<script setup lang="ts">
import { Plus, X } from "lucide-vue-next";
import { ref, useId, watch } from "vue";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { MAX_BRAND_LENGTH, MAX_BRANDS, validBrand } from "./brands";

/**
 * The controls of the brand filter: a text field whose Enter (or „Dodaj markę”) adds the typed brand as a chip, and the
 * chips with their ×. The API compares the brands exactly and there is no list of brands to choose from, so the field is
 * free text. Every change is emitted at once.
 */
const props = defineProps<{ brands: string[] }>();
const emit = defineEmits<{ change: [brands: string[]] }>();

const inputId = useId();
const hintId = useId();
const draft = ref("");
const hint = ref<string | null>(null);
const chips = ref<HTMLElement | null>(null);
const input = ref<InstanceType<typeof Input> | null>(null);

function add(): void {
  const brand = validBrand(draft.value);
  if (brand === null) {
    hint.value = draft.value.trim() === "" ? null : `Marka ma od 1 do ${MAX_BRAND_LENGTH} znaków i nie zawiera znaków sterujących.`;
    return;
  }
  if (!props.brands.includes(brand) && props.brands.length >= MAX_BRANDS) {
    hint.value = `Można wybrać najwyżej ${MAX_BRANDS} marek.`;
    return;
  }
  hint.value = null;
  draft.value = "";
  if (!props.brands.includes(brand)) {
    emit("change", [...props.brands, brand]);
  }
}

// The × that is pressed goes away with its chip, so once the brands change the focus goes to the × that takes its place,
// or to the field when there is none.
let focusIndex: number | null = null;

function remove(brand: string): void {
  focusIndex = props.brands.indexOf(brand);
  emit(
    "change",
    props.brands.filter((candidate) => candidate !== brand),
  );
}

watch(
  () => props.brands,
  () => {
    if (focusIndex === null) {
      return;
    }
    const buttons = chips.value?.querySelectorAll<HTMLElement>("button") ?? [];
    (buttons[Math.min(focusIndex, buttons.length - 1)] ?? (input.value?.$el as HTMLElement | undefined))?.focus();
    focusIndex = null;
  },
  { flush: "post" },
);
</script>

<template>
  <div class="flex flex-col gap-2">
    <div class="flex gap-2">
      <Label
        :for="inputId"
        class="sr-only"
      >Dodaj markę</Label>
      <Input
        :id="inputId"
        ref="input"
        v-model="draft"
        data-testid="brand-input"
        placeholder="Nazwa marki"
        :maxlength="MAX_BRAND_LENGTH"
        :aria-describedby="hintId"
        @keydown.enter.prevent="add"
      />
      <Button
        type="button"
        variant="outline"
        size="icon"
        aria-label="Dodaj markę"
        data-testid="brand-add"
        @click="add"
      >
        <Plus aria-hidden="true" />
      </Button>
    </div>
    <p
      :id="hintId"
      role="status"
      class="text-xs text-muted-foreground empty:hidden"
    >
      {{ hint }}
    </p>
    <ul
      v-if="brands.length > 0"
      ref="chips"
      aria-label="Wybrane marki"
      class="flex flex-wrap gap-1.5"
    >
      <li
        v-for="brand in brands"
        :key="brand"
        data-testid="brand-chip"
        class="inline-flex items-center gap-1 rounded-sm bg-interface-soft py-0.5 pr-1 pl-2 text-xs text-interface-hover"
      >
        {{ brand }}
        <button
          type="button"
          :aria-label="`Usuń markę ${brand}`"
          class="rounded-sm p-0.5 hover:bg-card"
          @click="remove(brand)"
        >
          <X
            class="size-3"
            aria-hidden="true"
          />
        </button>
      </li>
    </ul>
  </div>
</template>
