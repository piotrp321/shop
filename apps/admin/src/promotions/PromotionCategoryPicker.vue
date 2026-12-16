<script setup lang="ts">
import CategoryCombobox from "@/components/CategoryCombobox.vue";
import { useCategoryTree } from "@/composables/useCategoryTree";

/**
 * The category of a catalog promotion: one category of the tree of the panel. The tree is read when the picker is
 * shown (a promotion of variants or a cart one never asks for it); when it cannot be read the field says so.
 */
defineProps<{
  id: string;
  modelValue: string | null;
  disabled: boolean;
  invalid: boolean;
  describedBy?: string;
}>();

defineEmits<{ "update:modelValue": [value: string | null] }>();

const { nodes, error } = useCategoryTree();
</script>

<template>
  <CategoryCombobox
    :id="id"
    data-testid="category-input"
    label="Kategoria"
    placeholder="Wybierz kategorię"
    :nodes="nodes"
    :model-value="modelValue"
    :disabled="disabled || nodes.length === 0"
    :invalid="invalid"
    :described-by="describedBy"
    @update:model-value="$emit('update:modelValue', ($event as string | null) ?? null)"
  />
  <p
    v-if="error"
    data-testid="categories-error"
    role="alert"
    class="text-sm text-status-danger"
  >
    {{ error }}
  </p>
</template>
