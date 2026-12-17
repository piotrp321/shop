<script setup lang="ts">
import { computed, nextTick, ref } from "vue";
import { toast } from "vue-sonner";
import FormField from "@/components/FormField.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { focusAfterAction } from "@/lib/focus";
import { variantName } from "@/lib/variantName";
import { formatDateTime } from "@/prices/format";
import { formatDelta, movementReasonLabel, movementSourceLabel, movementTypeLabel } from "./format";
import { parseCount } from "./parseCount";
import type { CorrectionInput, ReceiptInput, StockChange } from "./stockChange";
import type { StockRow } from "./stockPage";
import { type StockHistoryItem, useStockHistory } from "./useStockHistory";
import { useVariantWarehouseStock, type VariantWarehouseStock } from "./useVariantWarehouseStock";
import WarehouseField from "./WarehouseField.vue";
import { useWarehouses } from "./warehouses";

/**
 * The windows of a stock: „Przyjęcie”, „Korekta”, „Magazyny” and „Historia stanu”, shared by the stock list and the card
 * of a product. A window follows its row by variant id in `rows`, so a reload shows the current stock in it. A receipt
 * and a correction are made in one warehouse chosen in the window (docs/features/warehouses/spec.md, P2): the list of
 * warehouses is read each time one of them opens and a single warehouse is chosen at once. `receiveStock`
 * and `correctStock` are the requests of the view (they keep the saved stock and reload after a conflict) and
 * `fallbackFocus` gives the element that takes the focus when the button that opened a window is gone.
 */
export type StockDialogRow = Pick<StockRow, "variantId" | "name" | "label" | "stock">;

const props = defineProps<{
  rows: StockDialogRow[];
  receiveStock: (variantId: string, input: ReceiptInput) => Promise<StockChange>;
  correctStock: (variantId: string, input: CorrectionInput) => Promise<StockChange>;
  fallbackFocus: () => HTMLElement | null;
}>();

const history = useStockHistory();
const warehouses = useWarehouses();

const WAREHOUSE_MISSING = "Wybierz magazyn.";

function warehouseCode(warehouseId: string): string {
  return warehouses.items.value.find((warehouse) => warehouse.warehouseId === warehouseId)?.code ?? "";
}

// The list of warehouses is read each time a receipt or a correction opens (also by „Spróbuj ponownie”). With a single
// warehouse there is nothing to choose: an open window that has none chosen yet takes it.
async function loadWarehouses(): Promise<void> {
  await warehouses.load();
  const items = warehouses.items.value;
  const only = items.length === 1 ? items[0]!.warehouseId : null;
  if (only === null) {
    return;
  }
  if (receivingId.value !== null && receiptWarehouseId.value === null) {
    receiptWarehouseId.value = only;
  }
  if (correctingId.value !== null && correctionWarehouseId.value === null) {
    correctionWarehouseId.value = only;
  }
}

function focusById(id: string): void {
  document.getElementById(id)?.focus();
}

const REASONS = [
  { label: "Inwentaryzacja", value: "inventory_count" },
  { label: "Uszkodzenie", value: "damage" },
  { label: "Zaginięcie", value: "loss" },
  { label: "Inne", value: "other" },
] as const;
type Reason = (typeof REASONS)[number]["value"];

function elementOf(target: { $el: unknown } | null): HTMLElement | undefined {
  return (target?.$el as HTMLElement | undefined) ?? undefined;
}

// Each window counts its openings and closings. A save answers only the window it was sent from: when the window was
// closed or opened again meanwhile (even for the same variant), the answer must not touch the new one.
let receiptSession = 0;
let correctionSession = 0;

// Receipt. The window follows the row by variant id, so a reload shows the current stock in it.
const receivingId = ref<string | null>(null);
const receivingName = ref("");
const receiving = computed(() => props.rows.find((row) => row.variantId === receivingId.value) ?? null);
const receiptWarehouseId = ref<string | null>(null);
const receiptWarehouseError = ref<string | null>(null);
const quantityText = ref("");
const receiptNote = ref("");
// The idempotency key of the receipt, made when the window opens: repeating the same receipt (e.g. after the answer was
// lost) sends the same key, so the API adds the units once. A new window is a new receipt and gets a new key.
let receiptKey = "";
const quantityError = ref<string | null>(null);
const receiptNoteError = ref<string | null>(null);
const receiptMessage = ref<string | null>(null);
const receiptSaving = ref(false);
const quantityInput = ref<InstanceType<typeof Input> | null>(null);
const receiptNoteInput = ref<InstanceType<typeof Textarea> | null>(null);
const receiptAlert = ref<InstanceType<typeof Alert> | null>(null);
// The button that opened the window: the focus goes back to it when the window closes.
let receiptOpener: HTMLElement | null = null;
const receiptOpen = computed({
  get: () => receivingId.value !== null,
  set: (open: boolean) => {
    if (!open) {
      closeReceipt();
    }
  },
});

function closeReceipt(): void {
  receiptSession++;
  receivingId.value = null;
  receiptSaving.value = false;
}

function openReceipt(row: StockDialogRow, trigger: HTMLElement): void {
  receiptSession++;
  receiptSaving.value = false;
  receiptKey = crypto.randomUUID();
  receiptOpener = trigger;
  receivingId.value = row.variantId;
  receivingName.value = variantName(row);
  receiptWarehouseId.value = null;
  receiptWarehouseError.value = null;
  void loadWarehouses();
  quantityText.value = "";
  receiptNote.value = "";
  quantityError.value = null;
  receiptNoteError.value = null;
  receiptMessage.value = null;
}

// The window opens on its first field, however it was opened (also with the Enter key, #273).
function focusQuantity(event: Event): void {
  event.preventDefault();
  elementOf(quantityInput.value)?.focus();
}

function returnReceiptFocus(event: Event): void {
  event.preventDefault();
  focusAfterAction(receiptOpener, props.fallbackFocus());
  receiptOpener = null;
}

async function saveReceipt(): Promise<void> {
  const item = receiving.value;
  if (item === null || receiptSaving.value) {
    return;
  }
  receiptWarehouseError.value = null;
  quantityError.value = null;
  receiptNoteError.value = null;
  receiptMessage.value = null;
  const warehouseId = receiptWarehouseId.value;
  const count = parseCount(quantityText.value, "Podaj ilość przyjętych sztuk.");
  if (warehouseId === null || !count.ok) {
    receiptWarehouseError.value = warehouseId === null ? WAREHOUSE_MISSING : null;
    quantityError.value = count.ok ? null : count.message;
    await focusReceiptProblem();
    return;
  }
  receiptSaving.value = true;
  const session = receiptSession;
  const name = variantName(item);
  const code = warehouseCode(warehouseId);
  const result = await props.receiveStock(item.variantId, { warehouseId, quantity: count.value, note: receiptNote.value, key: receiptKey });
  if (session !== receiptSession) {
    // The list has taken the outcome (the saved stock); this window is not the one that asked.
    return;
  }
  receiptSaving.value = false;
  if (result.status === "saved") {
    closeReceipt();
    toast.success(`Przyjęto ${count.value} szt. do magazynu ${code}: ${name}`);
    return;
  }
  receiptWarehouseError.value = result.status === "invalid" ? (result.fields.warehouseId ?? null) : null;
  quantityError.value = result.status === "invalid" ? (result.fields.quantity ?? null) : null;
  receiptNoteError.value = result.status === "invalid" ? (result.fields.note ?? null) : null;
  receiptMessage.value = result.message;
  await focusReceiptProblem();
}

// After a failed save the focus goes to what says why: the field that the API names, otherwise the message.
async function focusReceiptProblem(): Promise<void> {
  await nextTick();
  if (receiptWarehouseError.value !== null) {
    focusById("receive-warehouse");
    return;
  }
  const target = quantityError.value !== null ? quantityInput.value : receiptNoteError.value !== null ? receiptNoteInput.value : receiptAlert.value;
  elementOf(target)?.focus();
}

// Correction. The count is the one of the chosen warehouse, and the window shows the units of that warehouse (not of the
// whole variant) to compare it with. The version sent is the one of the row at the moment of saving, so after a conflict
// reloads the row the next attempt is based on the current stock; the units of the warehouses are then read again too.
const correctingId = ref<string | null>(null);
const correctingName = ref("");
const correcting = computed(() => props.rows.find((row) => row.variantId === correctingId.value) ?? null);
const correctionWarehouseId = ref<string | null>(null);
const correctionWarehouseError = ref<string | null>(null);
const correctionStock = useVariantWarehouseStock();
const chosenWarehouseCode = computed(() => (correctionWarehouseId.value === null ? "" : warehouseCode(correctionWarehouseId.value)));
const chosenWarehousePhysical = computed(() => (correctionWarehouseId.value === null ? null : correctionStock.physicalIn(correctionWarehouseId.value)));
const countedText = ref("");
const reason = ref<Reason>("inventory_count");
const reasonName = computed(() => REASONS.find((option) => option.value === reason.value)?.label ?? "");
const correctionNote = ref("");
const countedError = ref<string | null>(null);
const reasonError = ref<string | null>(null);
const correctionNoteError = ref<string | null>(null);
const correctionConflict = ref<string | null>(null);
const correctionMessage = ref<string | null>(null);
const correctionSaving = ref(false);
const countedInput = ref<InstanceType<typeof Input> | null>(null);
const reasonTrigger = ref<InstanceType<typeof SelectTrigger> | null>(null);
const correctionNoteInput = ref<InstanceType<typeof Textarea> | null>(null);
const correctionConflictAlert = ref<InstanceType<typeof Alert> | null>(null);
const correctionAlert = ref<InstanceType<typeof Alert> | null>(null);
let correctionOpener: HTMLElement | null = null;
const correctionOpen = computed({
  get: () => correctingId.value !== null,
  set: (open: boolean) => {
    if (!open) {
      closeCorrection();
    }
  },
});

function closeCorrection(): void {
  correctionSession++;
  correctionStock.close();
  correctingId.value = null;
  correctionSaving.value = false;
}

function openCorrection(row: StockDialogRow, trigger: HTMLElement): void {
  correctionSession++;
  correctionSaving.value = false;
  correctionOpener = trigger;
  correctingId.value = row.variantId;
  correctingName.value = variantName(row);
  correctionWarehouseId.value = null;
  correctionWarehouseError.value = null;
  void loadWarehouses();
  void correctionStock.open(row.variantId);
  countedText.value = "";
  reason.value = "inventory_count";
  correctionNote.value = "";
  countedError.value = null;
  reasonError.value = null;
  correctionNoteError.value = null;
  correctionConflict.value = null;
  correctionMessage.value = null;
}

// „Spróbuj ponownie” goes away while the units are read again; the focus then goes to the count field.
async function retryCorrectionStock(trigger: HTMLElement): Promise<void> {
  await correctionStock.reload();
  await nextTick();
  focusAfterAction(trigger, elementOf(countedInput.value) ?? null);
}

function focusCounted(event: Event): void {
  event.preventDefault();
  elementOf(countedInput.value)?.focus();
}

function returnCorrectionFocus(event: Event): void {
  event.preventDefault();
  focusAfterAction(correctionOpener, props.fallbackFocus());
  correctionOpener = null;
}

async function saveCorrection(): Promise<void> {
  const item = correcting.value;
  if (item === null || correctionSaving.value) {
    return;
  }
  correctionWarehouseError.value = null;
  countedError.value = null;
  reasonError.value = null;
  correctionNoteError.value = null;
  correctionConflict.value = null;
  correctionMessage.value = null;
  const warehouseId = correctionWarehouseId.value;
  const count = parseCount(countedText.value, "Podaj stan policzony.");
  if (warehouseId === null || !count.ok) {
    correctionWarehouseError.value = warehouseId === null ? WAREHOUSE_MISSING : null;
    countedError.value = count.ok ? null : count.message;
    await focusCorrectionProblem();
    return;
  }
  // The API requires the note for "Inne" too; checking it here only saves a round trip.
  if (reason.value === "other" && correctionNote.value.trim() === "") {
    correctionNoteError.value = "Przy powodzie „Inne” podaj notatkę.";
    await focusCorrectionProblem();
    return;
  }
  correctionSaving.value = true;
  const session = correctionSession;
  const name = variantName(item);
  const code = warehouseCode(warehouseId);
  const result = await props.correctStock(item.variantId, {
    warehouseId,
    physical: count.value,
    reason: reason.value,
    note: correctionNote.value,
    version: item.stock?.version ?? null,
  });
  if (session !== correctionSession) {
    return;
  }
  correctionSaving.value = false;
  if (result.status === "saved") {
    closeCorrection();
    toast.success(`Stan skorygowany w magazynie ${code}: ${name}`);
    return;
  }
  if (result.status === "conflict") {
    void correctionStock.reload();
  }
  showCorrectionFailure(result);
  await focusCorrectionProblem();
}

function showCorrectionFailure(result: Exclude<StockChange, { status: "saved" }>): void {
  switch (result.status) {
    case "invalid":
      correctionWarehouseError.value = result.fields.warehouseId ?? null;
      countedError.value = result.fields.physical ?? null;
      reasonError.value = result.fields.reason ?? null;
      correctionNoteError.value = result.fields.note ?? null;
      correctionMessage.value = result.message;
      break;
    case "conflict":
      correctionConflict.value = result.message;
      break;
    case "failed":
      correctionMessage.value = result.message;
      break;
  }
}

async function focusCorrectionProblem(): Promise<void> {
  await nextTick();
  if (correctionWarehouseError.value !== null) {
    focusById("correct-warehouse");
    return;
  }
  const target =
    countedError.value !== null
      ? countedInput.value
      : reasonError.value !== null
        ? reasonTrigger.value
        : correctionNoteError.value !== null
          ? correctionNoteInput.value
          : correctionConflict.value !== null
            ? correctionConflictAlert.value
            : correctionAlert.value;
  elementOf(target)?.focus();
}

// The history window is open while a variant is chosen. Its name is kept from the moment it was opened, since the list
// may move to another page meanwhile.
const historyName = ref("");
let historyOpener: HTMLElement | null = null;
const historyOpen = computed({
  get: () => history.variantId.value !== null,
  set: (open: boolean) => {
    if (!open) {
      history.close();
    }
  },
});

function openHistory(row: StockDialogRow, trigger: HTMLElement): void {
  historyName.value = variantName(row);
  historyOpener = trigger;
  void history.open(row.variantId);
}

function returnHistoryFocus(event: Event): void {
  event.preventDefault();
  focusAfterAction(historyOpener, props.fallbackFocus());
  historyOpener = null;
}

// „Pokaż więcej” and „Spróbuj ponownie” go away with what they fetched; the focus then goes to „Zamknij” of the window.
const closeHistoryButton = ref<InstanceType<typeof Button> | null>(null);

async function historyAction(trigger: HTMLElement, action: () => Promise<void>): Promise<void> {
  await action();
  await nextTick();
  focusAfterAction(trigger, elementOf(closeHistoryButton.value) ?? null);
}

type HistoryRow = StockHistoryItem & { key: string };
const historyRows = computed<HistoryRow[]>(() => history.items.value.map((entry, index) => ({ ...entry, key: String(index) })));
const historyColumns: ListColumn<HistoryRow>[] = [
  { key: "occurredAt", header: "Data", main: true },
  { key: "type", header: "Rodzaj" },
  { key: "warehouse", header: "Magazyn", hideBelow: "lg", text: (row) => row.warehouse?.code ?? "—" },
  { key: "physicalDelta", header: "Zmiana fizycznego", align: "right" },
  { key: "physicalAfter", header: "Stan fizyczny po zmianie", align: "right" },
  { key: "reservedDelta", header: "Zmiana zarezerwowanego", align: "right", hideBelow: "lg", text: (row) => formatDelta(row.reservedDelta) },
  { key: "reservedAfter", header: "Stan zarezerwowanego po zmianie", align: "right", hideBelow: "lg", text: (row) => String(row.reservedAfter) },
  { key: "reason", header: "Powód", hideBelow: "lg", text: (row) => movementReasonLabel(row.reason) },
  { key: "note", header: "Notatka", hideBelow: "lg", text: (row) => row.note ?? "—" },
  { key: "reference", header: "Referencja", hideBelow: "lg", text: (row) => row.reference ?? "—" },
  { key: "source", header: "Źródło", hideBelow: "lg", text: (row) => movementSourceLabel(row.source) },
  { key: "actor", header: "Pracownik", hideBelow: "lg", text: (row) => row.actorName ?? "—" },
];

// „Magazyny”: the units of the variant in each warehouse that has them (S5). Like the history, its name is kept from the
// moment it was opened.
const warehouseStock = useVariantWarehouseStock();
const warehouseStockName = ref("");
let warehouseStockOpener: HTMLElement | null = null;
const warehouseStockOpen = computed({
  get: () => warehouseStock.variantId.value !== null,
  set: (open: boolean) => {
    if (!open) {
      warehouseStock.close();
    }
  },
});

function openWarehouses(row: StockDialogRow, trigger: HTMLElement): void {
  warehouseStockName.value = variantName(row);
  warehouseStockOpener = trigger;
  void warehouseStock.open(row.variantId);
}

function returnWarehouseStockFocus(event: Event): void {
  event.preventDefault();
  focusAfterAction(warehouseStockOpener, props.fallbackFocus());
  warehouseStockOpener = null;
}

const warehouseStockColumns: ListColumn<VariantWarehouseStock>[] = [
  { key: "code", header: "Kod", main: true },
  { key: "name", header: "Nazwa" },
  { key: "physical", header: "Fizycznie", align: "right" },
];

const DIALOG_CLASS = "max-h-[calc(100dvh-2rem)] max-w-none overflow-y-auto sm:max-w-none";

defineExpose({ openReceipt, openCorrection, openWarehouses, openHistory });
</script>

<template>
  <Dialog v-model:open="receiptOpen">
    <DialogContent
      data-testid="receive-dialog"
      :class="`${DIALOG_CLASS} w-[min(28rem,calc(100vw-2rem))]`"
      @open-auto-focus="focusQuantity"
      @close-auto-focus="returnReceiptFocus"
    >
      <DialogHeader>
        <DialogTitle>Przyjęcie</DialogTitle>
        <DialogDescription class="font-semibold text-foreground">
          {{ receiving ? variantName(receiving) : receivingName }}
        </DialogDescription>
      </DialogHeader>
      <p
        v-if="receiving"
        class="text-sm text-muted-foreground"
      >
        Stan fizyczny: {{ receiving.stock?.physical ?? 0 }}. Nowy stan zobaczysz po zapisaniu.
      </p>
      <WarehouseField
        v-model="receiptWarehouseId"
        control-id="receive-warehouse"
        :warehouses="warehouses.items.value"
        :loading="warehouses.loading.value"
        :loaded="warehouses.loaded.value"
        :error="warehouses.error.value"
        :retry="loadWarehouses"
        :errors="receiptWarehouseError ? [receiptWarehouseError] : []"
        error-testid="receive-warehouse-error"
      />
      <Alert
        v-if="receiptMessage"
        ref="receiptAlert"
        data-testid="receive-error"
        variant="destructive"
        tabindex="-1"
      >
        <AlertDescription>{{ receiptMessage }}</AlertDescription>
      </Alert>
      <FormField
        control-id="receive-quantity"
        label="Przyjęta ilość (szt.)"
        :errors="quantityError ? [quantityError] : []"
        error-testid="receive-quantity-error"
      >
        <template #default="{ describedBy, invalid }">
          <Input
            id="receive-quantity"
            ref="quantityInput"
            v-model="quantityText"
            inputmode="numeric"
            autocomplete="off"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
            @keydown.enter.prevent="saveReceipt()"
          />
        </template>
      </FormField>
      <FormField
        control-id="receive-note"
        label="Notatka (opcjonalnie)"
        :errors="receiptNoteError ? [receiptNoteError] : []"
        error-testid="receive-note-error"
      >
        <template #default="{ describedBy, invalid }">
          <Textarea
            id="receive-note"
            ref="receiptNoteInput"
            v-model="receiptNote"
            data-testid="receive-note"
            rows="3"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
          />
        </template>
      </FormField>
      <DialogFooter>
        <Button
          type="button"
          variant="outline"
          data-testid="receive-cancel"
          @click="receiptOpen = false"
        >
          Wróć
        </Button>
        <Button
          type="button"
          variant="interface"
          data-testid="receive-submit"
          :disabled="receiving === null || receiptSaving"
          @click="saveReceipt()"
        >
          Przyjmij
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>

  <Dialog v-model:open="correctionOpen">
    <DialogContent
      data-testid="correct-dialog"
      :class="`${DIALOG_CLASS} w-[min(28rem,calc(100vw-2rem))]`"
      @open-auto-focus="focusCounted"
      @close-auto-focus="returnCorrectionFocus"
    >
      <DialogHeader>
        <DialogTitle>Korekta</DialogTitle>
        <DialogDescription class="font-semibold text-foreground">
          {{ correcting ? variantName(correcting) : correctingName }}
        </DialogDescription>
      </DialogHeader>
      <p
        v-if="correcting"
        class="text-sm text-muted-foreground"
      >
        Razem we wszystkich magazynach: fizyczny {{ correcting.stock?.physical ?? 0 }}, zarezerwowany {{ correcting.stock?.reserved ?? 0 }}.
      </p>
      <WarehouseField
        v-model="correctionWarehouseId"
        control-id="correct-warehouse"
        :warehouses="warehouses.items.value"
        :loading="warehouses.loading.value"
        :loaded="warehouses.loaded.value"
        :error="warehouses.error.value"
        :retry="loadWarehouses"
        :errors="correctionWarehouseError ? [correctionWarehouseError] : []"
        error-testid="correct-warehouse-error"
      />
      <Alert
        v-if="correctionWarehouseId !== null && correctionStock.error.value"
        data-testid="correct-warehouse-stock-error"
        variant="destructive"
        class="flex flex-wrap items-center gap-3"
      >
        <AlertDescription>{{ correctionStock.error.value }}</AlertDescription>
        <Button
          type="button"
          variant="outline"
          size="sm"
          data-testid="correct-warehouse-stock-retry"
          @click="retryCorrectionStock($event.currentTarget as HTMLElement)"
        >
          Spróbuj ponownie
        </Button>
      </Alert>
      <p
        v-else-if="correctionWarehouseId !== null"
        role="status"
        data-testid="correct-warehouse-stock"
        class="text-sm text-muted-foreground"
      >
        <template v-if="chosenWarehousePhysical === null">
          Wczytywanie stanu magazynu…
        </template>
        <template v-else>
          Stan w magazynie {{ chosenWarehouseCode }}: {{ chosenWarehousePhysical }} szt.
        </template>
      </p>
      <Alert
        v-if="correctionConflict"
        ref="correctionConflictAlert"
        data-testid="correct-conflict"
        tabindex="-1"
      >
        <AlertDescription>{{ correctionConflict }}</AlertDescription>
      </Alert>
      <Alert
        v-if="correctionMessage"
        ref="correctionAlert"
        data-testid="correct-error"
        variant="destructive"
        tabindex="-1"
      >
        <AlertDescription>{{ correctionMessage }}</AlertDescription>
      </Alert>
      <FormField
        control-id="correct-physical"
        label="Stan policzony (szt.)"
        :errors="countedError ? [countedError] : []"
        error-testid="correct-physical-error"
      >
        <template #default="{ describedBy, invalid }">
          <Input
            id="correct-physical"
            ref="countedInput"
            v-model="countedText"
            inputmode="numeric"
            autocomplete="off"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
            @keydown.enter.prevent="saveCorrection()"
          />
        </template>
      </FormField>
      <FormField
        control-id="correct-reason"
        label="Powód"
        :errors="reasonError ? [reasonError] : []"
        error-testid="correct-reason-error"
      >
        <template #default="{ describedBy, invalid }">
          <Select
            :model-value="reason"
            @update:model-value="reason = String($event) as Reason"
          >
            <SelectTrigger
              id="correct-reason"
              ref="reasonTrigger"
              data-testid="correct-reason"
              class="w-full"
              :aria-invalid="invalid ? 'true' : undefined"
              :aria-describedby="describedBy"
            >
              <SelectValue>{{ reasonName }}</SelectValue>
            </SelectTrigger>
            <SelectContent>
              <SelectItem
                v-for="option in REASONS"
                :key="option.value"
                :value="option.value"
              >
                {{ option.label }}
              </SelectItem>
            </SelectContent>
          </Select>
        </template>
      </FormField>
      <FormField
        control-id="correct-note"
        :label="reason === 'other' ? 'Notatka (wymagana)' : 'Notatka (opcjonalnie)'"
        :errors="correctionNoteError ? [correctionNoteError] : []"
        error-testid="correct-note-error"
      >
        <template #default="{ describedBy, invalid }">
          <Textarea
            id="correct-note"
            ref="correctionNoteInput"
            v-model="correctionNote"
            data-testid="correct-note"
            rows="3"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
          />
        </template>
      </FormField>
      <DialogFooter>
        <Button
          type="button"
          variant="outline"
          data-testid="correct-cancel"
          @click="correctionOpen = false"
        >
          Anuluj
        </Button>
        <Button
          type="button"
          variant="interface"
          data-testid="correct-submit"
          :disabled="correcting === null || correctionSaving"
          @click="saveCorrection()"
        >
          Zapisz korektę
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>

  <Dialog v-model:open="historyOpen">
    <DialogContent
      data-testid="history-dialog"
      :class="`${DIALOG_CLASS} w-[min(56rem,calc(100vw-2rem))]`"
      @close-auto-focus="returnHistoryFocus"
    >
      <DialogHeader>
        <DialogTitle>Historia stanu</DialogTitle>
        <DialogDescription class="font-semibold text-foreground">
          {{ historyName }}
        </DialogDescription>
      </DialogHeader>
      <Alert
        v-if="history.error.value"
        data-testid="history-error"
        variant="destructive"
        class="flex flex-wrap items-center gap-3"
      >
        <AlertDescription>{{ history.error.value }}</AlertDescription>
        <Button
          type="button"
          variant="outline"
          size="sm"
          data-testid="history-retry"
          @click="historyAction($event.currentTarget as HTMLElement, history.retry)"
        >
          Spróbuj ponownie
        </Button>
      </Alert>
      <DataTable
        label="Historia stanu"
        class="min-w-0"
        :columns="historyColumns"
        :rows="historyRows"
        :row-key="(row: HistoryRow) => row.key"
        row-testid="history-row"
        :loading="history.loading.value"
        :loaded="history.loaded.value"
        :error="null"
        :forbidden="false"
        :retry="async () => {}"
      >
        <template #cell-occurredAt="{ row }">
          <span data-testid="history-occurred-at">{{ formatDateTime(row.occurredAt) }}</span>
        </template>
        <template #cell-type="{ row }">
          <span data-testid="history-type">{{ movementTypeLabel(row.type) }}</span>
        </template>
        <template #cell-physicalDelta="{ row }">
          <span
            data-testid="history-physical-delta"
            class="whitespace-nowrap"
          >{{ formatDelta(row.physicalDelta) }}</span>
        </template>
        <template #cell-physicalAfter="{ row }">
          <span
            data-testid="history-physical-after"
            class="whitespace-nowrap"
          >{{ row.physicalAfter }}</span>
        </template>
        <template #cell-reservedDelta="{ row }">
          <span
            data-testid="history-reserved-delta"
            class="whitespace-nowrap"
          >{{ formatDelta(row.reservedDelta) }}</span>
        </template>
        <template #cell-reservedAfter="{ row }">
          <span
            data-testid="history-reserved-after"
            class="whitespace-nowrap"
          >{{ row.reservedAfter }}</span>
        </template>
        <template #cell-reason="{ row }">
          <span data-testid="history-reason">{{ movementReasonLabel(row.reason) }}</span>
        </template>
        <template #cell-note="{ row }">
          <span
            data-testid="history-note"
            class="break-words"
          >{{ row.note ?? "—" }}</span>
        </template>
        <template #cell-reference="{ row }">
          <span
            data-testid="history-reference"
            class="break-words"
          >{{ row.reference ?? "—" }}</span>
        </template>
        <template #cell-source="{ row }">
          <span data-testid="history-source">{{ movementSourceLabel(row.source) }}</span>
        </template>
        <template #cell-actor="{ row }">
          <span data-testid="history-actor">{{ row.actorName ?? "—" }}</span>
        </template>
        <template #cell-warehouse="{ row }">
          <span
            data-testid="history-warehouse"
            :title="row.warehouse?.name"
          >{{ row.warehouse?.code ?? "—" }}</span>
        </template>
        <template #empty>
          <p
            data-testid="history-empty"
            class="px-4 py-8 text-center text-sm text-muted-foreground"
          >
            Produkt nie ma jeszcze zmian stanu.
          </p>
        </template>
      </DataTable>
      <DialogFooter>
        <Button
          v-if="history.hasMore.value"
          type="button"
          variant="outline"
          data-testid="history-more"
          :aria-busy="history.loading.value"
          @click="historyAction($event.currentTarget as HTMLElement, history.loadMore)"
        >
          Pokaż więcej
        </Button>
        <Button
          ref="closeHistoryButton"
          type="button"
          variant="interface"
          data-testid="close-history"
          @click="historyOpen = false"
        >
          Zamknij
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>

  <Dialog v-model:open="warehouseStockOpen">
    <DialogContent
      data-testid="warehouses-dialog"
      :class="`${DIALOG_CLASS} w-[min(36rem,calc(100vw-2rem))]`"
      @close-auto-focus="returnWarehouseStockFocus"
    >
      <DialogHeader>
        <DialogTitle>Magazyny</DialogTitle>
        <DialogDescription class="font-semibold text-foreground">
          {{ warehouseStockName }}
        </DialogDescription>
      </DialogHeader>
      <DataTable
        label="Stan w magazynach"
        class="min-w-0"
        :columns="warehouseStockColumns"
        :rows="warehouseStock.items.value"
        :row-key="(row: VariantWarehouseStock) => row.warehouseId"
        row-testid="warehouse-stock-row"
        error-testid="warehouses-error"
        :loading="warehouseStock.loading.value"
        :loaded="warehouseStock.loaded.value"
        :error="warehouseStock.error.value"
        :forbidden="false"
        :retry="warehouseStock.reload"
      >
        <template #cell-code="{ row }">
          <span data-testid="warehouse-stock-code">{{ row.code }}</span>
        </template>
        <template #cell-name="{ row }">
          <span
            data-testid="warehouse-stock-name"
            class="break-words"
          >{{ row.name }}</span>
        </template>
        <template #cell-physical="{ row }">
          <span
            data-testid="warehouse-stock-physical"
            class="whitespace-nowrap tabular-nums"
          >{{ row.physical }}</span>
        </template>
        <template #empty>
          <p
            data-testid="warehouses-empty"
            class="px-4 py-8 text-center text-sm text-muted-foreground"
          >
            Wariant nie ma sztuk w żadnym magazynie.
          </p>
        </template>
      </DataTable>
      <DialogFooter>
        <Button
          type="button"
          variant="interface"
          data-testid="close-warehouses"
          @click="warehouseStockOpen = false"
        >
          Zamknij
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
