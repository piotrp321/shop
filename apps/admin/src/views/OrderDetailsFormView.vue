<script setup lang="ts">
import { computed, nextTick, ref, useId } from "vue";
import { RouterLink, useRoute, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import FormField from "@/components/FormField.vue";
import FormSafetyNotices from "@/components/FormSafetyNotices.vue";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import SaveBar from "@/components/SaveBar.vue";
import UnsavedChangesDialog from "@/components/UnsavedChangesDialog.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import { Skeleton } from "@/components/ui/skeleton";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import { type OrderDetailsFormData, type PickupPoint, useOrderDetailsForm } from "@/orders/useOrderDetailsForm";
import { usePickupPointSearch } from "@/orders/usePickupPointSearch";

type TextKey = Exclude<keyof OrderDetailsFormData, "pickupPoint" | "billingType">;
interface TextField {
  key: TextKey;
  path: string;
  label: string;
  autocomplete: string;
  inputmode?: "email" | "tel" | "numeric";
}

const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';
const FOCUSABLE = "input, textarea, select, button, a[href], [tabindex]";

const CONTACT: TextField[] = [
  { key: "email", path: "email", label: "E-mail", autocomplete: "off", inputmode: "email" },
  { key: "fullName", path: "fullName", label: "Imię i nazwisko", autocomplete: "off" },
  { key: "phone", path: "phone", label: "Telefon", autocomplete: "off", inputmode: "tel" },
];
const ADDRESS: TextField[] = [
  { key: "street", path: "street", label: "Ulica i numer", autocomplete: "off" },
  { key: "postalCode", path: "postalCode", label: "Kod pocztowy", autocomplete: "off", inputmode: "numeric" },
  { key: "city", path: "city", label: "Miejscowość", autocomplete: "off" },
];
const BILLING: TextField[] = [
  { key: "billingName", path: "billingDetails.name", label: "Nazwa albo imię i nazwisko", autocomplete: "off" },
  { key: "billingNip", path: "billingDetails.nip", label: "NIP", autocomplete: "off", inputmode: "numeric" },
  { key: "billingStreet", path: "billingDetails.street", label: "Ulica i numer", autocomplete: "off" },
  { key: "billingPostalCode", path: "billingDetails.postalCode", label: "Kod pocztowy", autocomplete: "off", inputmode: "numeric" },
  { key: "billingCity", path: "billingDetails.city", label: "Miejscowość", autocomplete: "off" },
];

const route = useRoute();
const router = useRouter();
const orderId = computed(() => String(route.params.orderId));
const backTo = computed(() => ({ name: "order-detail", params: { orderId: orderId.value } }));

const { form: data, view, loaded, loadError, busy, locked, safety, dirty, canSave, toPoint, closed, message, error, errorsAt, save, discard } = useOrderDetailsForm({
  orderId: () => orderId.value,
  onSaved: () => {
    void router.push(backTo.value);
  },
  onLateSaved: (text) => {
    toast.success(text);
  },
});
const pickup = usePickupPointSearch();

const prefix = useId();
const id = (key: string): string => `${prefix}-${key}`;
const billingFields = computed(() => BILLING.filter((field) => field.key !== "billingNip" || data.value.billingType === "company"));
const billingOptions = computed(() => [
  ...(toPoint.value ? [] : [{ value: "none", label: "Brak (faktura na dane kontaktowe)" }]),
  { value: "person", label: "Osoba prywatna" },
  { value: "company", label: "Firma" },
]);

// The point the order will have: the one chosen from the search, else its own.
const shownPoint = computed(() => data.value.pickupPoint ?? view.value?.pickupPoint ?? null);

const root = ref<HTMLElement | null>(null);
const header = ref<InstanceType<typeof PageHeader> | null>(null);
const chosenHeading = ref<HTMLElement | null>(null);

function pointLine(point: { name: string; code: string; street: string; postalCode: string; city: string }): string {
  return `${point.name} (${point.code}), ${point.street}, ${point.postalCode} ${point.city}`;
}

async function choose(point: PickupPoint): Promise<void> {
  data.value.pickupPoint = point;
  await nextTick();
  // The button goes with the results that stay: the focus goes to the point the order will have.
  chosenHeading.value?.focus();
}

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

const title = computed(() => (loadError.value ? "Nie udało się wczytać zamówienia" : "Edycja danych"));
const crumbs = computed(() => [
  { label: "Zamówienia", to: { name: "orders" } },
  { label: view.value?.number ?? "Zamówienie", to: backTo.value },
  { label: "Edycja danych" },
]);
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-3"
  >
    <PageHeader
      ref="header"
      :title="title"
      :crumbs="crumbs"
    />

    <Alert
      v-if="loadError"
      data-testid="load-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ loadError }}</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink :to="{ name: 'orders' }">
            Wróć do listy zamówień
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>
    <Skeleton
      v-else-if="!loaded"
      class="h-80 w-full"
    />

    <template v-else-if="view">
      <div class="flex max-w-3xl min-w-0 flex-col gap-3">
        <Alert
          v-if="!view.canEditDetails"
          data-testid="not-editable"
        >
          <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <span>Danych tego zamówienia nie można już zmienić: zmiana jest możliwa w zamówieniu nowym albo opłaconym, przed wysyłką.</span>
            <Button
              as-child
              variant="outline"
              size="sm"
            >
              <RouterLink :to="backTo">
                Wróć do zamówienia
              </RouterLink>
            </Button>
          </AlertDescription>
        </Alert>
        <Alert
          v-if="error"
          data-testid="form-error"
          data-form-error
          variant="destructive"
        >
          <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <span>{{ error }}</span>
            <Button
              v-if="closed"
              as-child
              variant="outline"
              size="sm"
            >
              <RouterLink :to="backTo">
                Wróć do zamówienia
              </RouterLink>
            </Button>
          </AlertDescription>
        </Alert>
        <FormSafetyNotices
          :safety="safety"
          :list-to="backTo"
          list-label="Zamówienie"
          @restored="focusHeader"
        />

        <!-- Off while a save runs and for an order whose details can no longer change (the API would refuse them). -->
        <fieldset
          :disabled="locked || !view.canEditDetails"
          class="flex min-w-0 flex-col gap-3"
        >
          <FormSection
            title="Kontakt"
            :description="view.customerId === null ? 'Nowy e-mail opłaconego zamówienia dostaje nowy link do zamówienia, a dotychczasowy link przestaje działać. O innych zmianach klient nie dostaje wiadomości.' : 'Klient nie dostaje wiadomości o zmianie.'"
          >
            <div class="grid gap-4 md:grid-cols-2">
              <FormField
                v-for="field in CONTACT"
                :key="field.key"
                :control-id="id(field.key)"
                :label="field.label"
                :errors="errorsAt(field.path)"
                :error-testid="`${field.key}-error`"
              >
                <template #default="{ describedBy, invalid }">
                  <Input
                    :id="id(field.key)"
                    v-model="data[field.key]"
                    :data-testid="`${field.key}-input`"
                    :autocomplete="field.autocomplete"
                    :inputmode="field.inputmode"
                    :disabled="field.key === 'email' && !view.emailChangeable"
                    :aria-invalid="invalid ? 'true' : undefined"
                    :aria-describedby="describedBy"
                  />
                </template>
                <template
                  v-if="field.key === 'email' && !view.emailChangeable"
                  #hint
                >
                  <span data-testid="email-locked-hint">E-mail zamówienia gościa poprawisz po jego opłaceniu: gość płaci linkiem wysłanym na obecny adres.</span>
                </template>
              </FormField>
            </div>
          </FormSection>

          <FormSection
            v-if="!toPoint"
            title="Adres dostawy"
          >
            <div class="grid gap-4 md:grid-cols-2">
              <FormField
                v-for="field in ADDRESS"
                :key="field.key"
                :control-id="id(field.key)"
                :label="field.label"
                :errors="errorsAt(field.path)"
                :error-testid="`${field.key}-error`"
              >
                <template #default="{ describedBy, invalid }">
                  <Input
                    :id="id(field.key)"
                    v-model="data[field.key]"
                    :data-testid="`${field.key}-input`"
                    :autocomplete="field.autocomplete"
                    :inputmode="field.inputmode"
                    :aria-invalid="invalid ? 'true' : undefined"
                    :aria-describedby="describedBy"
                  />
                </template>
              </FormField>
            </div>
          </FormSection>

          <FormSection
            v-else
            title="Punkt odbioru"
          >
            <div class="flex flex-col gap-1">
              <h3
                ref="chosenHeading"
                tabindex="-1"
                class="text-sm font-medium"
              >
                {{ data.pickupPoint ? "Nowy punkt" : "Punkt zamówienia" }}
              </h3>
              <p
                data-testid="pickup-point"
                class="text-sm"
              >
                {{ shownPoint ? pointLine(shownPoint) : "" }}
              </p>
              <p
                v-for="text in errorsAt('pickupPointId')"
                :key="text"
                data-form-error
                data-testid="pickupPointId-error"
                class="text-sm text-destructive"
              >
                {{ text }}
              </p>
            </div>
            <form
              role="search"
              class="flex flex-col gap-1.5"
              @submit.prevent="pickup.search()"
            >
              <Label :for="id('pickup-query')">Szukaj innego punktu</Label>
              <div class="flex gap-2">
                <Input
                  :id="id('pickup-query')"
                  v-model="pickup.query.value"
                  data-testid="pickup-query"
                  autocomplete="off"
                  :aria-describedby="id('pickup-hint')"
                />
                <Button
                  type="submit"
                  variant="secondary"
                  data-testid="pickup-search"
                >
                  Szukaj
                </Button>
              </div>
              <p
                :id="id('pickup-hint')"
                class="text-sm text-muted-foreground"
              >
                Początek kodu pocztowego albo nazwa miejscowości.
              </p>
            </form>
            <div
              aria-live="polite"
              data-testid="pickup-results"
              class="flex flex-col gap-2"
            >
              <p
                v-if="pickup.state.value === 'loading'"
                class="text-sm text-muted-foreground"
              >
                Szukamy punktów…
              </p>
              <p
                v-else-if="pickup.state.value === 'error'"
                class="text-sm text-destructive"
              >
                {{ pickup.error.value }}
              </p>
              <p
                v-else-if="pickup.state.value === 'done' && pickup.points.value.length === 0"
                class="text-sm text-muted-foreground"
              >
                Nie znaleźliśmy punktów. Spróbuj innego kodu albo miejscowości.
              </p>
              <ul
                v-else-if="pickup.state.value === 'done'"
                class="flex flex-col divide-y divide-separator rounded-md border border-separator"
              >
                <li
                  v-for="point in pickup.points.value"
                  :key="point.id"
                  data-testid="pickup-result"
                  class="flex flex-wrap items-center justify-between gap-2 p-3"
                >
                  <span class="min-w-0 text-sm break-words">
                    {{ pointLine(point) }}
                    <span class="block text-muted-foreground">{{ point.openingHours }}</span>
                  </span>
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :aria-label="`Wybierz: ${point.name} (${point.code})`"
                    :aria-pressed="data.pickupPoint?.id === point.id"
                    @click="choose(point)"
                  >
                    {{ data.pickupPoint?.id === point.id ? "Wybrany" : "Wybierz" }}
                  </Button>
                </li>
              </ul>
            </div>
          </FormSection>

          <FormSection title="Dane do faktury">
            <div class="flex flex-col gap-1.5">
              <span
                :id="id('billing-label')"
                class="text-sm leading-none font-medium"
              >Faktura dla</span>
              <RadioGroup
                v-model="data.billingType"
                data-testid="billing-type"
                class="flex flex-wrap gap-x-6 gap-y-2"
                orientation="horizontal"
                :aria-labelledby="id('billing-label')"
              >
                <div
                  v-for="option in billingOptions"
                  :key="option.value"
                  class="flex items-center gap-2"
                >
                  <RadioGroupItem
                    :id="id(`billing-${option.value}`)"
                    :value="option.value"
                    :data-testid="`billing-${option.value}`"
                  />
                  <Label :for="id(`billing-${option.value}`)">
                    {{ option.label }}
                  </Label>
                </div>
              </RadioGroup>
              <p
                v-for="text in errorsAt('billingDetails')"
                :key="text"
                data-form-error
                data-testid="billingDetails-error"
                class="text-sm text-destructive"
              >
                {{ text }}
              </p>
            </div>
            <div
              v-if="data.billingType !== 'none'"
              class="grid gap-4 md:grid-cols-2"
            >
              <FormField
                v-for="field in billingFields"
                :key="field.key"
                :control-id="id(field.key)"
                :label="field.label"
                :errors="errorsAt(field.path)"
                :error-testid="`${field.key}-error`"
              >
                <template #default="{ describedBy, invalid }">
                  <Input
                    :id="id(field.key)"
                    v-model="data[field.key]"
                    :data-testid="`${field.key}-input`"
                    :autocomplete="field.autocomplete"
                    :inputmode="field.inputmode"
                    :aria-invalid="invalid ? 'true' : undefined"
                    :aria-describedby="describedBy"
                  />
                </template>
              </FormField>
            </div>
          </FormSection>
        </fieldset>
      </div>

      <SaveBar
        v-if="dirty && view.canEditDetails"
        :busy="busy"
        :save-disabled="!canSave"
        @save="submit"
        @discard="discardChanges"
        @cancel="router.push(backTo)"
      />
    </template>

    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="header?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
