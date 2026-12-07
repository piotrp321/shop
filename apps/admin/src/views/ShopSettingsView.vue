<script setup lang="ts">
import { nextTick, ref, useId } from "vue";
import { toast } from "vue-sonner";
import FormField from "@/components/FormField.vue";
import FormSafetyNotices from "@/components/FormSafetyNotices.vue";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import SaveBar from "@/components/SaveBar.vue";
import UnsavedChangesDialog from "@/components/UnsavedChangesDialog.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Skeleton } from "@/components/ui/skeleton";
import { Switch } from "@/components/ui/switch";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import { useShopSettingsForm } from "@/settings/useShopSettingsForm";

// What a failed save moves the focus to: the first error mark or field marked invalid, in the order of the document.
const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';
const FOCUSABLE = "input, textarea, select, button, a[href], [tabindex]";

const { form: data, loaded, loadError, busy, locked, safety, dirty, canSave, message, error, errorsAt, save, discard } = useShopSettingsForm({
  // The answer of a save the administrator gave up on turned out to be a success: only this is said.
  onLateSaved: (text) => {
    toast.success(text);
  },
});

const ids = {
  sellerName: useId(),
  sellerNip: useId(),
  sellerStreet: useId(),
  sellerPostalCode: useId(),
  sellerCity: useId(),
  ksefEnabled: useId(),
  ksefSimulateRejections: useId(),
};

const root = ref<HTMLElement | null>(null);
const header = ref<InstanceType<typeof PageHeader> | null>(null);

// A save that succeeds says so in a toast and the focus goes to the H1 (the bar it was on goes away); a save that fails moves
// the focus to the first field with an error, else to the message above the form.
async function submit(): Promise<void> {
  const result = await save();
  if (result === null) {
    return;
  }
  await nextTick();
  if (result === "success") {
    if (message.value) {
      toast.success(message.value);
    }
    header.value?.focus();
    return;
  }
  const target = root.value?.querySelector<HTMLElement>(FIRST_ERROR);
  if (!target) {
    return;
  }
  if (!target.matches(FOCUSABLE)) {
    target.tabIndex = -1;
  }
  target.focus({ preventScroll: true });
  target.scrollIntoView({ block: "center" });
}

async function discardChanges(): Promise<void> {
  const messageHasFocus = discard();
  await nextTick();
  if (!messageHasFocus) {
    header.value?.focus();
  }
}

function focusHeader(): void {
  header.value?.focus();
}

const { open: leaveOpen, leave } = useUnsavedChangesGuard(() => dirty.value);

const crumbs = [{ label: "System" }, { label: "Ustawienia sklepu" }];

// The text of an error is the colour of the status „danger”: the contrast of the default one is lower on the card.
const ERROR_ALERT = "border-status-danger text-status-danger *:data-[slot=alert-description]:text-status-danger";
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-6"
  >
    <PageHeader
      ref="header"
      title="Ustawienia sklepu"
      :crumbs="crumbs"
    />

    <Alert
      v-if="loadError"
      data-testid="load-error"
      variant="destructive"
      :class="ERROR_ALERT"
    >
      <AlertDescription>{{ loadError }}</AlertDescription>
    </Alert>
    <Skeleton
      v-else-if="!loaded || data === null"
      class="h-80 w-full"
    />

    <template v-else>
      <Alert
        v-if="error"
        data-testid="form-error"
        data-form-error
        variant="destructive"
        :class="ERROR_ALERT"
      >
        <AlertDescription>{{ error }}</AlertDescription>
      </Alert>
      <FormSafetyNotices
        :safety="safety"
        :list-to="{ name: 'shop-settings' }"
        list-label="Ustawienia sklepu"
        @restored="focusHeader"
      />

      <!-- While a save runs and while a read replaces the form nothing can be typed: the answer rebuilds the form from the API. -->
      <fieldset
        :disabled="locked"
        class="flex max-w-3xl min-w-0 flex-col gap-6"
      >
        <FormSection title="Dane sprzedawcy">
          <FormField
            :control-id="ids.sellerName"
            label="Nazwa"
            :errors="errorsAt('sellerName')"
            error-testid="seller-name-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                :id="ids.sellerName"
                v-model="data.sellerName"
                data-testid="seller-name-input"
                autocomplete="off"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="describedBy"
              />
            </template>
            <template #hint>
              Pełna nazwa firmy, tak jak na fakturze.
            </template>
          </FormField>
          <FormField
            :control-id="ids.sellerNip"
            label="NIP"
            :errors="errorsAt('sellerNip')"
            error-testid="seller-nip-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                :id="ids.sellerNip"
                v-model="data.sellerNip"
                data-testid="seller-nip-input"
                autocomplete="off"
                inputmode="numeric"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="describedBy"
              />
            </template>
            <template #hint>
              10 cyfr; spacje i myślniki są pomijane.
            </template>
          </FormField>
          <FormField
            :control-id="ids.sellerStreet"
            label="Ulica i numer"
            :errors="errorsAt('sellerStreet')"
            error-testid="seller-street-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                :id="ids.sellerStreet"
                v-model="data.sellerStreet"
                data-testid="seller-street-input"
                autocomplete="off"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="describedBy"
              />
            </template>
          </FormField>
          <FormField
            :control-id="ids.sellerPostalCode"
            label="Kod pocztowy"
            :errors="errorsAt('sellerPostalCode')"
            error-testid="seller-postal-code-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                :id="ids.sellerPostalCode"
                v-model="data.sellerPostalCode"
                data-testid="seller-postal-code-input"
                autocomplete="off"
                inputmode="numeric"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="describedBy"
              />
            </template>
            <template #hint>
              W formacie 00-000.
            </template>
          </FormField>
          <FormField
            :control-id="ids.sellerCity"
            label="Miejscowość"
            :errors="errorsAt('sellerCity')"
            error-testid="seller-city-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                :id="ids.sellerCity"
                v-model="data.sellerCity"
                data-testid="seller-city-input"
                autocomplete="off"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="describedBy"
              />
            </template>
          </FormField>
        </FormSection>

        <FormSection title="Fakturowanie i KSeF">
          <FormField
            :control-id="ids.ksefEnabled"
            :errors="errorsAt('ksefEnabled')"
            error-testid="ksef-enabled-error"
          >
            <template #default="{ describedBy, invalid }">
              <div class="flex items-center gap-3">
                <Switch
                  :id="ids.ksefEnabled"
                  v-model="data.ksefEnabled"
                  data-testid="ksef-enabled"
                  :aria-invalid="invalid ? 'true' : undefined"
                  :aria-describedby="describedBy"
                />
                <Label :for="ids.ksefEnabled">
                  Wysyłaj dokumenty do KSeF (atrapa)
                </Label>
              </div>
            </template>
            <template #hint>
              Dokumenty trafiają do lokalnej atrapy KSeF, nie do Ministerstwa Finansów. Zmiana dotyczy dokumentów wystawionych po zapisie.
            </template>
          </FormField>
          <FormField
            :control-id="ids.ksefSimulateRejections"
            :errors="errorsAt('ksefSimulateRejections')"
            error-testid="ksef-rejections-error"
          >
            <template #default="{ describedBy, invalid }">
              <div class="flex items-center gap-3">
                <Switch
                  :id="ids.ksefSimulateRejections"
                  v-model="data.ksefSimulateRejections"
                  data-testid="ksef-rejections"
                  :aria-invalid="invalid ? 'true' : undefined"
                  :aria-describedby="describedBy"
                />
                <Label :for="ids.ksefSimulateRejections">
                  Symuluj odrzucenia KSeF
                </Label>
              </div>
            </template>
            <template #hint>
              Atrapa odrzuca wysyłane dokumenty, żeby można było sprawdzić obsługę błędów.
            </template>
          </FormField>
        </FormSection>
      </fieldset>

      <SaveBar
        v-if="dirty"
        :busy="busy"
        :save-disabled="!canSave"
        @save="submit"
        @discard="discardChanges"
      />
    </template>

    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="header?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
