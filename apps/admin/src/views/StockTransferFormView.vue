<script setup lang="ts">
import { Plus, X } from "lucide-vue-next";
import { nextTick, ref, useId } from "vue";
import { useRouter } from "vue-router";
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
import { TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { Textarea } from "@/components/ui/textarea";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import WarehouseField from "@/inventory/WarehouseField.vue";
import { utf16MaxLength } from "@/lib/textLimit";
import { variantName } from "@/lib/variantName";
import StockTransferVariantPicker from "@/stock-transfers/StockTransferVariantPicker.vue";
import { type DraftLine, type SourceStock, useStockTransferForm } from "@/stock-transfers/useStockTransferForm";

// What a failed save moves the focus to: the first error mark or field marked invalid, in the order of the document.
const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';
const FOCUSABLE = "input, textarea, select, button, a[href], [tabindex]";
const NOTE_MAX_LENGTH = 500;
const HEAD = "px-2.5 text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase";

const router = useRouter();

const { form: data, warehouses, busy, locked, safety, dirty, canSave, error, errorsAt, chosenIds, addLine, removeLine, sourceStock, retryStock, save } =
  useStockTransferForm({
    onSaved: (transfer) => {
      toast.success(`Utworzono przesunięcie ${transfer.number}.`);
      void router.push({ name: "stock-transfer", params: { id: transfer.transferId } });
    },
    onLateSaved: (text) => {
      toast.success(text);
    },
  });

const ids = { source: useId(), destination: useId(), note: useId(), lines: useId() };

const root = ref<HTMLElement | null>(null);
const header = ref<InstanceType<typeof PageHeader> | null>(null);
const picker = ref<InstanceType<typeof StockTransferVariantPicker> | null>(null);
const opener = ref<InstanceType<typeof Button> | null>(null);
const pickerOpen = ref(false);

const lineName = (line: DraftLine) => variantName({ name: line.productName, label: line.label });

function stockText(stock: SourceStock): string {
  switch (stock.state) {
    case "noSource":
      return "Wybierz magazyn źródłowy";
    case "loading":
      return "Wczytywanie…";
    case "error":
      return "Nie udało się pobrać stanu";
    case "loaded":
      return `${stock.physical} szt.`;
  }
}

async function togglePicker(): Promise<void> {
  pickerOpen.value = !pickerOpen.value;
  if (pickerOpen.value) {
    await nextTick();
    picker.value?.focusSearch();
  }
}

async function closePicker(): Promise<void> {
  pickerOpen.value = false;
  await nextTick();
  (opener.value?.$el as HTMLElement | undefined)?.focus();
}

// The button of the removed line is gone: the focus goes to the button of the next line, else to the search of the open
// choice, else to the button that opens it (as in the promotion form).
async function removeChosen(variantId: string): Promise<void> {
  const index = data.value.lines.findIndex((line) => line.variantId === variantId);
  const nextId = data.value.lines[index + 1]?.variantId;
  removeLine(variantId);
  await nextTick();
  const next = [...(root.value?.querySelectorAll<HTMLElement>("[data-testid=line-row]") ?? [])].find((row) => row.dataset.variantId === nextId);
  const nextButton = next?.querySelector<HTMLElement>("[data-testid=remove-line]");
  if (nextButton) {
    nextButton.focus();
  } else if (pickerOpen.value) {
    picker.value?.focusSearch();
  } else {
    (opener.value?.$el as HTMLElement | undefined)?.focus();
  }
}

// A save that succeeds says so in a toast and opens the transfer (the page focus takes its H1). A save that fails moves the
// focus to the first field with an error, else to the message above the form.
async function submit(): Promise<void> {
  const result = await save();
  if (result === null || result === "success") {
    return;
  }
  await nextTick();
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

const { open: leaveOpen, leave } = useUnsavedChangesGuard(() => dirty.value);
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-3"
  >
    <PageHeader
      ref="header"
      title="Nowe przesunięcie"
      :crumbs="[{ label: 'Magazyn' }, { label: 'Przesunięcia', to: { name: 'stock-transfers' } }, { label: 'Nowe przesunięcie' }]"
    />

    <Alert
      v-if="error"
      data-testid="form-error"
      data-form-error
      variant="destructive"
    >
      <AlertDescription>{{ error }}</AlertDescription>
    </Alert>
    <FormSafetyNotices
      :safety="safety"
      :list-to="{ name: 'stock-transfers' }"
      list-label="Lista przesunięć"
    />

    <!-- While the save runs nothing can be typed: the answer decides what the form is. The choice of variants is outside
         the fieldset (its scrolling region must stay focusable) and turns its controls off itself. -->
    <FormSection title="Utwórz przesunięcie">
      <div class="flex min-w-0 flex-col gap-6">
        <fieldset
          :disabled="locked"
          class="flex min-w-0 flex-col gap-3"
        >
          <div class="flex flex-col gap-4">
            <h3 class="text-base font-medium text-heading">
              Trasa
            </h3>
            <div class="grid gap-4 md:grid-cols-2">
              <WarehouseField
                v-model="data.sourceWarehouseId"
                :control-id="ids.source"
                label="Magazyn źródłowy"
                :warehouses="warehouses.items.value"
                :loading="warehouses.loading.value"
                :loaded="warehouses.loaded.value"
                :error="warehouses.error.value"
                :errors="errorsAt('sourceWarehouseId')"
                error-testid="source-error"
                :retry="warehouses.load"
                :disabled="locked"
              />
              <WarehouseField
                v-model="data.destinationWarehouseId"
                :control-id="ids.destination"
                label="Magazyn docelowy"
                :warehouses="warehouses.items.value"
                :loading="warehouses.loading.value"
                :loaded="warehouses.loaded.value"
                :error="warehouses.error.value"
                :errors="errorsAt('destinationWarehouseId')"
                error-testid="destination-error"
                :retry="warehouses.load"
                :disabled="locked"
              />
            </div>
          </div>
        </fieldset>

        <div class="flex flex-col gap-4">
          <h3 class="text-base font-medium text-heading">
            Pozycje
          </h3>
          <div class="flex flex-wrap items-center justify-between gap-3">
            <p
              :id="ids.lines"
              data-testid="lines-summary"
              class="text-sm text-muted-foreground"
            >
              Pozycje: {{ data.lines.length }}
            </p>
            <Button
              ref="opener"
              type="button"
              variant="outline"
              data-testid="open-picker"
              :disabled="locked"
              :aria-expanded="pickerOpen"
              @click="togglePicker"
            >
              <Plus aria-hidden="true" />
              Dodaj warianty
            </Button>
          </div>
          <p
            v-for="text in errorsAt('lines')"
            :key="text"
            data-testid="lines-error"
            data-form-error
            class="text-sm text-status-danger"
          >
            {{ text }}
          </p>

          <StockTransferVariantPicker
            v-if="pickerOpen"
            ref="picker"
            :chosen="chosenIds"
            :locked="locked"
            @add="addLine"
            @close="closePicker"
          />

          <p
            v-if="data.lines.length === 0"
            data-testid="lines-empty"
            class="py-4 text-center text-sm text-muted-foreground"
          >
            Nie dodano wariantów. Znajdź je po nazwie produktu albo SKU.
          </p>
          <div
            v-else
            role="region"
            aria-label="Pozycje przesunięcia"
            tabindex="0"
            class="overflow-x-auto"
          >
            <table class="w-full caption-bottom text-sm">
              <TableHeader>
                <TableRow class="bg-muted hover:bg-muted">
                  <TableHead
                    scope="col"
                    :class="HEAD"
                  >
                    Produkt
                  </TableHead>
                  <TableHead
                    scope="col"
                    :class="[HEAD, 'hidden text-right sm:table-cell']"
                  >
                    Fizycznie w źródle
                  </TableHead>
                  <TableHead
                    scope="col"
                    :class="HEAD"
                  >
                    Ilość
                  </TableHead>
                  <TableHead
                    scope="col"
                    :class="[HEAD, 'text-right']"
                  >
                    Akcje
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow
                  v-for="(line, index) in data.lines"
                  :key="line.variantId"
                  data-testid="line-row"
                  :data-variant-id="line.variantId"
                >
                  <TableCell class="px-2.5 py-3 align-top whitespace-normal">
                    <span
                      data-testid="line-name"
                      class="font-bold break-words text-heading"
                    >{{ line.productName }}</span>
                    <span class="block text-xs text-muted-foreground">{{ line.label === "" ? "Wariant domyślny" : line.label }}</span>
                    <span
                      data-testid="line-sku"
                      class="block text-xs break-all text-muted-foreground"
                    >SKU: {{ line.sku === "" ? "—" : line.sku }}</span>
                    <!-- Below 640 px the units in the source are a line of the product, not a column of their own. -->
                    <span class="block text-xs text-muted-foreground sm:hidden">Fizycznie w źródle: {{ stockText(sourceStock(line.variantId)) }}</span>
                    <p
                      v-for="text in errorsAt(`lines[${index}].variantId`)"
                      :key="text"
                      data-testid="line-variant-error"
                      data-form-error
                      class="text-sm text-status-danger"
                    >
                      {{ text }}
                    </p>
                  </TableCell>
                  <TableCell class="hidden px-2.5 py-3 text-right align-top whitespace-nowrap tabular-nums sm:table-cell">
                    <span data-testid="line-source-stock">{{ stockText(sourceStock(line.variantId)) }}</span>
                    <Button
                      v-if="sourceStock(line.variantId).state === 'error'"
                      type="button"
                      variant="outline"
                      size="sm"
                      class="mt-1"
                      data-testid="retry-stock"
                      :disabled="locked"
                      :aria-label="`Pobierz stan ponownie: ${lineName(line)}`"
                      @click="retryStock(line.variantId)"
                    >
                      Spróbuj ponownie
                    </Button>
                  </TableCell>
                  <TableCell class="w-28 min-w-24 px-2.5 py-3 align-top">
                    <FormField
                      :control-id="`${ids.lines}-q-${index}`"
                      :errors="errorsAt(`lines[${index}].quantity`)"
                      error-testid="line-quantity-error"
                    >
                      <template #default="{ describedBy, invalid }">
                        <Input
                          :id="`${ids.lines}-q-${index}`"
                          v-model="line.quantity"
                          data-testid="line-quantity"
                          inputmode="numeric"
                          autocomplete="off"
                          class="text-right tabular-nums"
                          :disabled="locked"
                          :aria-label="`Ilość: ${lineName(line)}`"
                          :aria-invalid="invalid ? 'true' : undefined"
                          :aria-describedby="describedBy"
                        />
                      </template>
                    </FormField>
                  </TableCell>
                  <TableCell class="px-2.5 py-3 text-right align-top">
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      data-testid="remove-line"
                      :disabled="locked"
                      :aria-label="`Usuń: ${lineName(line)}`"
                      @click="removeChosen(line.variantId)"
                    >
                      <X aria-hidden="true" />
                      <span class="hidden sm:inline">Usuń</span>
                    </Button>
                  </TableCell>
                </TableRow>
              </TableBody>
            </table>
          </div>
        </div>

        <fieldset
          :disabled="locked"
          class="flex min-w-0 flex-col gap-3"
        >
          <div class="flex flex-col gap-4">
            <h3 class="text-base font-medium text-heading">
              Notatka
            </h3>
            <FormField
              :control-id="ids.note"
              label="Notatka (opcjonalnie)"
              :errors="errorsAt('note')"
              error-testid="note-error"
            >
              <template #default="{ describedBy, invalid }">
                <Textarea
                  :id="ids.note"
                  v-model="data.note"
                  data-testid="note-input"
                  rows="3"
                  :maxlength="utf16MaxLength(NOTE_MAX_LENGTH)"
                  :aria-invalid="invalid ? 'true' : undefined"
                  :aria-describedby="describedBy"
                />
              </template>
              <template #hint>
                Najwyżej {{ NOTE_MAX_LENGTH }} znaków, np. powód przesunięcia.
              </template>
            </FormField>
          </div>
        </fieldset>
      </div>
    </FormSection>

    <SaveBar
      creating
      new-label="Nowe przesunięcie"
      :busy="busy"
      :save-disabled="!canSave"
      @save="submit"
      @cancel="router.push({ name: 'stock-transfers' })"
    />

    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="header?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
