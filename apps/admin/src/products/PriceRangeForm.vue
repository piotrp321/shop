<script setup lang="ts">
import { ref, useId, watch } from "vue";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { groszeText, type PriceRange, parsePriceRange } from "./priceRange";

/** The fields of the price filter: „od” and „do” in złoty, validated by `parsePriceRange`; `apply` carries grosze, `done` follows it. */
const props = defineProps<{ min: number | null; max: number | null }>();
const emit = defineEmits<{ apply: [range: PriceRange]; done: [] }>();

const ids = { from: useId(), to: useId(), error: useId() };
const from = ref(props.min === null ? "" : groszeText(props.min));
const to = ref(props.max === null ? "" : groszeText(props.max));
const error = ref<string | null>(null);

// A range set from outside (the address, „Wyczyść filtry”) is what the fields show.
watch(
  () => [props.min, props.max] as const,
  ([min, max]) => {
    from.value = min === null ? "" : groszeText(min);
    to.value = max === null ? "" : groszeText(max);
    error.value = null;
  },
);

function apply(): void {
  const parsed = parsePriceRange(from.value, to.value);
  if (!parsed.ok) {
    error.value = parsed.message;
    return;
  }
  error.value = null;
  emit("apply", parsed.range);
  emit("done");
}

function clear(): void {
  from.value = "";
  to.value = "";
  error.value = null;
  emit("apply", { min: null, max: null });
  emit("done");
}
</script>

<template>
  <form
    class="flex flex-col gap-3"
    novalidate
    @submit.prevent="apply"
  >
    <div class="flex items-center gap-2">
      <div class="min-w-0 flex-1">
        <Label
          :for="ids.from"
          class="sr-only"
        >Cena od (zł)</Label>
        <Input
          :id="ids.from"
          v-model="from"
          data-testid="price-from"
          inputmode="decimal"
          placeholder="od (zł)"
          :aria-invalid="error !== null || undefined"
          :aria-describedby="error !== null ? ids.error : undefined"
        />
      </div>
      <span class="text-muted-foreground">–</span>
      <div class="min-w-0 flex-1">
        <Label
          :for="ids.to"
          class="sr-only"
        >Cena do (zł)</Label>
        <Input
          :id="ids.to"
          v-model="to"
          data-testid="price-to"
          inputmode="decimal"
          placeholder="do (zł)"
          :aria-invalid="error !== null || undefined"
          :aria-describedby="error !== null ? ids.error : undefined"
        />
      </div>
    </div>
    <p
      v-if="error"
      :id="ids.error"
      role="alert"
      data-testid="price-error"
      class="text-xs text-destructive"
    >
      {{ error }}
    </p>
    <div class="flex gap-2">
      <Button
        type="submit"
        size="sm"
        data-testid="price-apply"
      >
        Zastosuj
      </Button>
      <Button
        type="button"
        size="sm"
        variant="outline"
        data-testid="price-clear"
        @click="clear"
      >
        Wyczyść
      </Button>
    </div>
  </form>
</template>
