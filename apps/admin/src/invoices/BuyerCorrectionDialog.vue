<script setup lang="ts">
import { computed, nextTick, reactive, ref, useId } from "vue";
import FormField from "@/components/FormField.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import { utf16MaxLength } from "@/lib/textLimit";
import type { BuyerField, CorrectBuyerBody, CorrectionResult, Invoice } from "./useInvoiceDetail";

/**
 * The correction of the buyer of an invoice (docs/features/invoicing/spec.md, F10): the billing details as in the
 * checkout, filled with the buyer of the document; „Wystaw korektę” is off until a field differs from the filled data
 * (the API refuses the unchanged buyer too, after the rules of the checkout). After a correction of the buyer of the
 * document the current buyer is the one of that correction, so the window blocks nothing and the API says an unchanged
 * buyer. The API decides everything: the same NIP (or a person) gives a
 * correction of the data, another NIP a correction to zero and a new invoice; its 422 is said at the fields. While the
 * correction is on the way the fields take no typing and the window cannot be dismissed. The view opens the window with
 * `start` and gets `done` with the result after a saved correction or a conflict, which close it.
 */
const props = defineProps<{
  correct: (body: CorrectBuyerBody) => Promise<CorrectionResult>;
}>();
const emit = defineEmits<{ done: [result: "saved" | "conflict", message: string | null]; closed: [] }>();

const DIALOG_CLASS = "max-h-[calc(100dvh-2rem)] max-w-none overflow-y-auto sm:max-w-none w-[min(32rem,calc(100vw-2rem))]";
const LIMITS = { name: 200, street: 100, city: 60 };

const ids = { type: useId(), typeLabel: useId(), name: useId(), nip: useId(), street: useId(), postalCode: useId(), city: useId(), unchanged: useId() };

const open = ref(false);
const sending = ref(false);
const number = ref("");
const form = reactive<CorrectBuyerBody>({ type: "person", name: "", nip: null, street: "", postalCode: "", city: "" });
const filled = ref("");
const errors = ref<Partial<Record<BuyerField, string>>>({});
const message = ref<string | null>(null);
const content = ref<HTMLElement | null>(null);
const alert = ref<InstanceType<typeof Alert> | null>(null);
const body = (): CorrectBuyerBody => ({ ...form, nip: form.type === "company" ? form.nip : null });
const unchanged = computed(() => JSON.stringify(body()) === filled.value);
const submitOff = computed(() => sending.value || unchanged.value);
// Counts the openings and closings: an answer reaches only the window it was sent from.
let session = 0;

/** Opens the window for the invoice shown, filled with its buyer. */
function start(invoice: Invoice): void {
  session++;
  number.value = invoice.number;
  const buyer = invoice.buyer;
  form.type = buyer.type === "company" ? "company" : "person";
  form.name = buyer.name;
  form.nip = buyer.nip;
  form.street = buyer.street;
  form.postalCode = buyer.postalCode;
  form.city = buyer.city;
  const corrected = invoice.related.some((document) => document.correctionKind === "buyer" && document.correctedInvoiceId === invoice.invoiceId);
  filled.value = corrected ? "" : JSON.stringify(body());
  errors.value = {};
  message.value = null;
  sending.value = false;
  open.value = true;
}

defineExpose({ start });

function close(): void {
  session++;
  sending.value = false;
  open.value = false;
}

function onOpenChange(next: boolean): void {
  if (!next && !sending.value) {
    close();
  }
}

function selectType(value: unknown): void {
  if (!sending.value && (value === "company" || value === "person")) {
    form.type = value;
  }
}

function elementOf(target: { $el: unknown } | null): HTMLElement | undefined {
  return (target?.$el as HTMLElement | undefined) ?? undefined;
}

// After a refusal: the first field with an error, else the message of the window.
async function focusProblem(): Promise<void> {
  await nextTick();
  const field = content.value?.querySelector<HTMLElement>("[aria-invalid=true]");
  (field ?? elementOf(alert.value))?.focus();
}

async function submit(): Promise<void> {
  if (submitOff.value) {
    return;
  }
  errors.value = {};
  message.value = null;
  const sentFrom = session;
  sending.value = true;
  const result = await props.correct(body());
  if (sentFrom !== session) {
    return;
  }
  sending.value = false;
  switch (result.status) {
    case "saved":
      close();
      emit("done", "saved", null);
      break;
    case "conflict":
      close();
      emit("done", "conflict", result.message);
      break;
    case "invalid":
      errors.value = result.fields;
      message.value = result.message;
      void focusProblem();
      break;
    case "failed":
    case "unknown":
      message.value = result.message;
      void focusProblem();
      break;
    case "ignored":
      close();
      break;
  }
}

const fieldErrors = (field: BuyerField) => (errors.value[field] ? [errors.value[field]] : []);

function focusFirstField(event: Event): void {
  event.preventDefault();
  content.value?.querySelector<HTMLElement>(`#${CSS.escape(ids.name)}`)?.focus();
}

function onCloseAutoFocus(event: Event): void {
  event.preventDefault();
  emit("closed");
}
</script>

<template>
  <Dialog
    :open="open"
    @update:open="onOpenChange"
  >
    <DialogContent
      data-testid="buyer-correction-dialog"
      :class="DIALOG_CLASS"
      @open-auto-focus="focusFirstField"
      @close-auto-focus="onCloseAutoFocus"
    >
      <div
        ref="content"
        class="flex flex-col gap-4"
      >
        <DialogHeader>
          <DialogTitle>Korekta danych nabywcy <span class="whitespace-nowrap">{{ number }}</span></DialogTitle>
          <DialogDescription>
            Ten sam NIP albo osoba prywatna daje korektę danych. Inny NIP daje korektę do zera i nową fakturę.
          </DialogDescription>
        </DialogHeader>
        <Alert
          v-if="message"
          ref="alert"
          data-testid="buyer-correction-error"
          variant="destructive"
          tabindex="-1"
          role="alert"
        >
          <AlertDescription>{{ message }}</AlertDescription>
        </Alert>
        <form
          class="flex flex-col gap-4"
          novalidate
          @submit.prevent="submit()"
        >
          <div class="flex flex-col gap-2">
            <span
              :id="ids.typeLabel"
              class="text-sm leading-none font-medium"
            >Nabywca</span>
            <RadioGroup
              :model-value="form.type"
              data-testid="buyer-type"
              class="flex flex-wrap gap-x-6 gap-y-2"
              orientation="horizontal"
              :aria-labelledby="ids.typeLabel"
              :aria-invalid="errors.type ? 'true' : undefined"
              @update:model-value="selectType"
            >
              <div
                v-for="option in [
                  { value: 'person', label: 'Osoba prywatna' },
                  { value: 'company', label: 'Firma' },
                ]"
                :key="option.value"
                class="flex items-center gap-2"
              >
                <RadioGroupItem
                  :id="`${ids.type}-${option.value}`"
                  :value="option.value"
                  :data-testid="`buyer-type-${option.value}`"
                />
                <Label :for="`${ids.type}-${option.value}`">
                  {{ option.label }}
                </Label>
              </div>
            </RadioGroup>
            <p
              v-if="errors.type"
              data-form-error
              class="text-sm text-status-danger"
            >
              {{ errors.type }}
            </p>
          </div>
          <FormField
            v-slot="{ describedBy, invalid }"
            :control-id="ids.name"
            :label="form.type === 'company' ? 'Nazwa firmy' : 'Imię i nazwisko'"
            :errors="fieldErrors('name')"
            error-testid="buyer-name-error"
          >
            <Input
              :id="ids.name"
              v-model="form.name"
              data-testid="buyer-name"
              autocomplete="off"
              :maxlength="utf16MaxLength(LIMITS.name)"
              :readonly="sending"
              :aria-describedby="describedBy"
              :aria-invalid="invalid ? 'true' : undefined"
            />
          </FormField>
          <FormField
            v-if="form.type === 'company'"
            v-slot="{ describedBy, invalid }"
            :control-id="ids.nip"
            label="NIP"
            :errors="fieldErrors('nip')"
            error-testid="buyer-nip-error"
          >
            <Input
              :id="ids.nip"
              :model-value="form.nip ?? ''"
              data-testid="buyer-nip"
              inputmode="numeric"
              autocomplete="off"
              maxlength="20"
              :readonly="sending"
              :aria-describedby="describedBy"
              :aria-invalid="invalid ? 'true' : undefined"
              @update:model-value="form.nip = String($event ?? '')"
            />
          </FormField>
          <FormField
            v-slot="{ describedBy, invalid }"
            :control-id="ids.street"
            label="Ulica i numer"
            :errors="fieldErrors('street')"
            error-testid="buyer-street-error"
          >
            <Input
              :id="ids.street"
              v-model="form.street"
              data-testid="buyer-street"
              autocomplete="off"
              :maxlength="utf16MaxLength(LIMITS.street)"
              :readonly="sending"
              :aria-describedby="describedBy"
              :aria-invalid="invalid ? 'true' : undefined"
            />
          </FormField>
          <div class="grid gap-4 sm:grid-cols-[8rem_minmax(0,1fr)]">
            <FormField
              v-slot="{ describedBy, invalid }"
              :control-id="ids.postalCode"
              label="Kod pocztowy"
              :errors="fieldErrors('postalCode')"
              error-testid="buyer-postal-code-error"
            >
              <Input
                :id="ids.postalCode"
                v-model="form.postalCode"
                data-testid="buyer-postal-code"
                autocomplete="off"
                maxlength="10"
                :readonly="sending"
                :aria-describedby="describedBy"
                :aria-invalid="invalid ? 'true' : undefined"
              />
            </FormField>
            <FormField
              v-slot="{ describedBy, invalid }"
              :control-id="ids.city"
              label="Miejscowość"
              :errors="fieldErrors('city')"
              error-testid="buyer-city-error"
            >
              <Input
                :id="ids.city"
                v-model="form.city"
                data-testid="buyer-city"
                autocomplete="off"
                :maxlength="utf16MaxLength(LIMITS.city)"
                :readonly="sending"
                :aria-describedby="describedBy"
                :aria-invalid="invalid ? 'true' : undefined"
              />
            </FormField>
          </div>
          <p
            v-if="unchanged"
            :id="ids.unchanged"
            class="text-sm text-muted-foreground"
          >
            Zmień dane nabywcy, aby wystawić korektę.
          </p>
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              data-testid="buyer-correction-cancel"
              @click="onOpenChange(false)"
            >
              Wróć
            </Button>
            <Button
              type="submit"
              variant="interface"
              data-testid="buyer-correction-submit"
              class="aria-disabled:opacity-50"
              :aria-disabled="submitOff ? 'true' : undefined"
              :aria-describedby="unchanged ? ids.unchanged : undefined"
            >
              Wystaw korektę
            </Button>
          </DialogFooter>
        </form>
      </div>
    </DialogContent>
  </Dialog>
</template>
