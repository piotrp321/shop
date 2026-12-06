<script setup lang="ts">
import { computed, nextTick, ref, useId } from "vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { utf16MaxLength } from "@/lib/textLimit";
import type { NoteResult } from "./useOrderDetail";

/** The API's limit of a note, in code points after trimming (docs/features/admin-tools/spec.md, N2). */
const NOTE_MAX = 2000;
const SAVED_MESSAGE = "Notatka dodana.";
const REQUIRED_MESSAGE = "Notatka jest wymagana.";

/**
 * The form „Dodaj notatkę” under the timeline of an order (docs/features/admin-tools/spec.md, N7). The draft is the
 * view's (`v-model`), so that the guard of unsaved changes sees it. The text goes to the API as typed: the API trims it
 * and judges it; the form only stops a blank one. While the note is saved the field is read-only and the button is
 * inactive through `aria-disabled`, so that it keeps the focus. After a save the field is empty and „Notatka dodana.” is
 * said in the live region; a violation of the text is at the field, which gets the focus, any other failure is in the
 * region of the error, which gets the focus.
 */
const props = defineProps<{ busy: boolean; submit: (text: string) => Promise<NoteResult> }>();
const draft = defineModel<string>({ required: true });

const id = useId();
const fieldError = ref<string | null>(null);
const formError = ref<string | null>(null);
const status = ref("");
const field = ref<InstanceType<typeof Textarea> | null>(null);
const errorRegion = ref<HTMLElement | null>(null);

// The counter shows code points, as the API counts them; it decides nothing.
const length = computed(() => [...draft.value].length);
const describedBy = computed(() => [`${id}-count`, fieldError.value !== null ? `${id}-error` : null].filter((part) => part !== null).join(" "));

function fieldElement(): HTMLTextAreaElement | null {
  return (field.value?.$el as HTMLTextAreaElement | undefined) ?? null;
}

async function save(): Promise<void> {
  if (props.busy) {
    return;
  }
  status.value = "";
  formError.value = null;
  if (draft.value.trim() === "") {
    fieldError.value = REQUIRED_MESSAGE;
    await nextTick();
    fieldElement()?.focus();
    return;
  }
  fieldError.value = null;
  const result = await props.submit(draft.value);
  switch (result.status) {
    case "saved":
      draft.value = "";
      status.value = SAVED_MESSAGE;
      return;
    case "invalid":
      fieldError.value = result.message;
      await nextTick();
      fieldElement()?.focus();
      return;
    case "failed":
    case "unknown":
      formError.value = result.message;
      await nextTick();
      errorRegion.value?.focus();
      return;
    case "ignored":
      return;
  }
}
</script>

<template>
  <form
    data-testid="order-note-form"
    class="flex flex-col gap-3"
    novalidate
    @submit.prevent="save()"
  >
    <div
      aria-live="polite"
      data-testid="order-note-status"
      class="text-sm text-status-success empty:hidden"
    >
      {{ status }}
    </div>
    <div
      ref="errorRegion"
      role="alert"
      tabindex="-1"
      data-testid="order-note-error-region"
    >
      <Alert
        v-if="formError"
        variant="destructive"
        data-testid="order-note-error"
        data-form-error
        class="border-status-danger text-status-danger *:data-[slot=alert-description]:text-status-danger"
      >
        <AlertDescription>{{ formError }}</AlertDescription>
      </Alert>
    </div>
    <div class="flex flex-col gap-1.5">
      <Label :for="`${id}-text`">Nowa notatka</Label>
      <Textarea
        :id="`${id}-text`"
        ref="field"
        v-model="draft"
        data-testid="order-note-input"
        rows="3"
        :readonly="busy"
        :maxlength="utf16MaxLength(NOTE_MAX)"
        :aria-invalid="fieldError !== null ? 'true' : undefined"
        :aria-describedby="describedBy"
      />
      <p
        :id="`${id}-count`"
        data-testid="order-note-count"
        class="text-sm text-muted-foreground tabular-nums"
      >
        Znaki: {{ length }} z {{ NOTE_MAX }}. Notatkę widzą tylko pracownicy.
      </p>
      <p
        v-if="fieldError"
        :id="`${id}-error`"
        data-testid="order-note-field-error"
        data-form-error
        class="text-sm text-status-danger"
      >
        {{ fieldError }}
      </p>
    </div>
    <div>
      <Button
        type="submit"
        variant="interface"
        data-testid="order-note-submit"
        :aria-disabled="busy ? 'true' : undefined"
      >
        Dodaj notatkę
      </Button>
    </div>
  </form>
</template>
