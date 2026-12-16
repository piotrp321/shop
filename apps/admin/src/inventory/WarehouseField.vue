<script setup lang="ts">
import { nextTick } from "vue";
import FormField from "@/components/FormField.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { focusAfterAction } from "@/lib/focus";
import type { Warehouse } from "./warehouses";
import WarehouseCombobox from "./WarehouseCombobox.vue";

/**
 * The required „Magazyn” field of the receipt and correction dialogs (docs/features/warehouses/spec.md, P2): the
 * combobox over the list of `useWarehouses()` with what that list is in. While it loads the field is off and says so; a
 * failure is an alert with „Spróbuj ponownie” (`retry`, after which the focus goes to the field, or to the button
 * again when the list still failed); an empty list says that a warehouse must be added first.
 * `errors` are the messages of the field (none chosen, a 422 at `warehouseId`).
 */
const props = defineProps<{
  controlId: string;
  warehouses: Warehouse[];
  loading: boolean;
  loaded: boolean;
  error: string | null;
  modelValue: string | null;
  errors: string[];
  errorTestid: string;
  retry: () => Promise<void>;
  disabled?: boolean;
  /** The label of the field; „Magazyn” when not given. */
  label?: string;
}>();

const emit = defineEmits<{ "update:modelValue": [value: string] }>();

async function retryAndRefocus(): Promise<void> {
  await props.retry();
  await nextTick();
  focusAfterAction(document.getElementById(`${props.controlId}-retry`), document.getElementById(props.controlId));
}
</script>

<template>
  <FormField
    :control-id="controlId"
    :errors="errors"
    :error-testid="errorTestid"
  >
    <template #default="{ describedBy, invalid }">
      <WarehouseCombobox
        :id="controlId"
        :label="label"
        :warehouses="warehouses"
        :model-value="modelValue"
        :disabled="disabled || loading || warehouses.length === 0"
        :invalid="invalid"
        :described-by="describedBy"
        @update:model-value="emit('update:modelValue', $event)"
      />
      <p
        v-if="loading"
        role="status"
        :data-testid="`${controlId}-loading`"
        class="text-sm text-muted-foreground"
      >
        Wczytywanie magazynów…
      </p>
      <Alert
        v-else-if="error"
        :data-testid="`${controlId}-load-error`"
        variant="destructive"
        class="flex flex-wrap items-center gap-3"
      >
        <AlertDescription>{{ error }}</AlertDescription>
        <Button
          :id="`${controlId}-retry`"
          type="button"
          variant="outline"
          size="sm"
          :data-testid="`${controlId}-retry`"
          @click="retryAndRefocus()"
        >
          Spróbuj ponownie
        </Button>
      </Alert>
      <p
        v-else-if="loaded && warehouses.length === 0"
        :data-testid="`${controlId}-empty`"
        class="text-sm text-muted-foreground"
      >
        Nie ma żadnego magazynu. Dodaj go na ekranie „Magazyny”.
      </p>
    </template>
  </FormField>
</template>
