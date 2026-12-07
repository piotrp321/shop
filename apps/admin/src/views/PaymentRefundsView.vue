<script setup lang="ts">
import { CircleCheck } from "lucide-vue-next";
import { computed, nextTick, ref, useId } from "vue";
import { RouterLink } from "vue-router";
import { toast } from "vue-sonner";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { focusAfterAction } from "@/lib/focus";
import { utf16MaxLength } from "@/lib/textLimit";
import { providerLabel, refundReasonLabel } from "@/payment-refunds/format";
import { EMPTY_COMPLETED_MESSAGE, EMPTY_PENDING_MESSAGE, type PaymentRefundItem, type RefundState, usePaymentRefundList } from "@/payment-refunds/usePaymentRefundList";
import { formatDateTime, formatMoney } from "@/prices/format";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import { canExport } from "@/csv/csvExport";
import { useAuthStore } from "@/stores/auth";

const auth = useAuthStore();
const list = usePaymentRefundList();
const { query, state, saving, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

const STATE_OPTIONS: { value: RefundState; label: string }[] = [
  { value: "pending", label: "Do wykonania" },
  { value: "completed", label: "Wykonane" },
];
const stateFilterId = useId();
const stateLabel = computed(() => STATE_OPTIONS.find((option) => option.value === state.value)?.label);
const pending = computed(() => state.value === "pending");
const emptyText = computed(() => (pending.value ? EMPTY_PENDING_MESSAGE : EMPTY_COMPLETED_MESSAGE));

function selectState(value: unknown): void {
  const option = STATE_OPTIONS.find((candidate) => candidate.value === value);
  if (option !== undefined) {
    conflict.value = null;
    list.setState(option.value);
  }
}

const UNKNOWN_NUMBER = "Nieznany numer";
const orderName = (refund: PaymentRefundItem) => (refund.orderNumber === null ? "nieznane zamówienie" : refund.orderNumber);
const amountOf = (refund: PaymentRefundItem) => formatMoney(refund.amount, refund.currency);

const columns = computed<ListColumn<PaymentRefundItem>[]>(() => [
  { key: "order", header: "Zamówienie", main: true },
  { key: "provider", header: "Dostawca", hideBelow: "lg", text: (refund) => providerLabel(refund.provider) },
  { key: "amount", header: "Kwota", align: "right" },
  { key: "reason", header: "Powód" },
  { key: "requiredAt", header: "Do zwrotu od", hideBelow: "md", text: (refund) => formatDateTime(refund.refund.requiredAt) },
  ...(pending.value ? [{ key: "actions", header: "Akcje", align: "right" } as const] : [{ key: "completion", header: "Wykonany" } as const]),
]);

const COMPLETE_LABEL = "Oznacz jako wykonany";
const actionsOf = (): RowAction[] => [{ key: "complete", label: COMPLETE_LABEL, icon: CircleCheck, testid: "complete-payment-refund" }];

const header = ref<InstanceType<typeof PageHeader> | null>(null);
// After a conflict the list is loaded again and the page, not the window, says what happened.
const conflict = ref<string | null>(null);
const conflictAlert = ref<InstanceType<typeof Alert> | null>(null);

// ---- The window of the completion ---------------------------------------------------------------------------------

const DIALOG_CLASS = "max-h-[calc(100dvh-2rem)] max-w-none overflow-y-auto sm:max-w-none w-[min(28rem,calc(100vw-2rem))]";
const NOTE_MAX_LENGTH = 500;

const dialogOpen = ref(false);
// The refund the window is about; it stays after the window closes, so that the title does not go empty while it fades.
const selected = ref<PaymentRefundItem | null>(null);
const note = ref("");
const noteError = ref<string | null>(null);
const dialogMessage = ref<string | null>(null);
// True from the moment the completion leaves the window until the API answers: the window cannot be dismissed and the
// note takes no typing.
const sending = ref(false);
// Counts the openings and closings: an answer reaches only the window it was sent from.
let session = 0;
let opener: HTMLElement | null = null;
let afterClose: "done" | "conflict" | null = null;

const noteInput = ref<InstanceType<typeof Input> | null>(null);
const dialogAlert = ref<InstanceType<typeof Alert> | null>(null);

function elementOf(target: { $el: unknown } | null): HTMLElement | undefined {
  return (target?.$el as HTMLElement | undefined) ?? undefined;
}

function openCompletion(refund: PaymentRefundItem, trigger: HTMLElement): void {
  session++;
  opener = trigger;
  afterClose = null;
  selected.value = refund;
  note.value = "";
  noteError.value = null;
  dialogMessage.value = null;
  dialogOpen.value = true;
}

function closeDialog(): void {
  session++;
  sending.value = false;
  dialogOpen.value = false;
}

// The staff member closes the window (Escape, a click outside, „Wróć”, „Zamknij”): not while its completion is on the way.
function dismissDialog(): void {
  if (!sending.value) {
    closeDialog();
  }
}

function onOpenChange(open: boolean): void {
  if (!open) {
    dismissDialog();
  }
}

function focusNote(event: Event): void {
  event.preventDefault();
  elementOf(noteInput.value)?.focus();
}

// After the conflict to its message; otherwise back to the button that opened the window, and to the H1 when its row is
// gone (the refund done leaves the refunds to do), never to the body.
function onCloseAutoFocus(event: Event): void {
  event.preventDefault();
  const mode = afterClose;
  const trigger = opener;
  afterClose = null;
  opener = null;
  void nextTick(() => {
    if (mode === "conflict") {
      elementOf(conflictAlert.value)?.focus();
    } else {
      focusAfterAction(trigger, header.value?.heading ?? null);
    }
  });
}

async function focusProblem(): Promise<void> {
  await nextTick();
  elementOf(noteError.value !== null ? noteInput.value : dialogAlert.value)?.focus();
}

async function submit(): Promise<void> {
  const refund = selected.value;
  if (refund === null || !dialogOpen.value || sending.value || saving.value) {
    return;
  }
  noteError.value = null;
  dialogMessage.value = null;
  const sentFrom = session;
  sending.value = true;
  const result = await list.complete(refund.paymentId, note.value);
  if (sentFrom !== session) {
    return;
  }
  sending.value = false;
  switch (result.status) {
    case "saved":
      conflict.value = null;
      afterClose = "done";
      toast.success("Zwrot płatności oznaczony jako wykonany.");
      closeDialog();
      break;
    case "conflict":
      conflict.value = result.message;
      afterClose = "conflict";
      closeDialog();
      break;
    case "invalid":
      noteError.value = result.note;
      dialogMessage.value = result.message;
      void focusProblem();
      break;
    case "failed":
      dialogMessage.value = result.message;
      void focusProblem();
      break;
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      ref="header"
      title="Zwroty płatności"
      :crumbs="[{ label: 'Zamówienia', to: { name: 'orders' } }, { label: 'Zwroty płatności' }]"
    />

    <Alert
      v-if="conflict"
      ref="conflictAlert"
      data-testid="payment-refunds-conflict"
      tabindex="-1"
    >
      <AlertDescription>{{ conflict }}</AlertDescription>
    </Alert>

    <Card class="gap-0 py-0">
      <ListToolbar
        :filtered="false"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
      >
        <template #filters>
          <div class="flex flex-col gap-1.5">
            <Label :for="stateFilterId">
              Stan
            </Label>
            <Select
              :model-value="state"
              @update:model-value="selectState"
            >
              <SelectTrigger
                :id="stateFilterId"
                data-testid="state-filter"
                class="w-44"
              >
                <SelectValue>{{ stateLabel }}</SelectValue>
              </SelectTrigger>
              <SelectContent>
                <SelectItem
                  v-for="option in STATE_OPTIONS"
                  :key="option.value"
                  :value="option.value"
                >
                  {{ option.label }}
                </SelectItem>
              </SelectContent>
            </Select>
          </div>
        </template>
        <template #actions>
          <CsvExportButton
            v-if="canExport(auth.staff, 'payment_refunds') && !forbidden"
            type="payment_refunds"
            :filters="list.exportFilters"
          />
        </template>
      </ListToolbar>

      <DataTable
        label="Lista zwrotów płatności"
        :columns="columns"
        :rows="items"
        :row-key="(refund: PaymentRefundItem) => refund.paymentId"
        row-testid="payment-refund-row"
        error-testid="payment-refunds-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-order="{ row }">
          <RouterLink
            data-testid="refund-order-link"
            class="rounded-sm font-bold break-words text-heading hover:underline"
            :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
          >
            {{ row.orderNumber ?? UNKNOWN_NUMBER }}
          </RouterLink>
        </template>
        <template #cell-provider="{ row }">
          <span data-testid="refund-provider">{{ providerLabel(row.provider) }}</span>
        </template>
        <template #cell-amount="{ row }">
          <span
            data-testid="refund-amount"
            class="whitespace-nowrap tabular-nums"
          >{{ amountOf(row) }}</span>
        </template>
        <template #cell-reason="{ row }">
          <span data-testid="refund-reason">{{ refundReasonLabel(row.refund.reason) }}</span>
        </template>
        <template #cell-requiredAt="{ row }">
          <span data-testid="refund-required-at">{{ formatDateTime(row.refund.requiredAt) }}</span>
        </template>
        <template #cell-completion="{ row }">
          <div
            v-if="row.refund.completion"
            data-testid="refund-completion"
            class="flex min-w-0 flex-col"
          >
            <span data-testid="refund-completed">{{ formatDateTime(row.refund.completion.completedAt) }}<template v-if="row.refund.completion.staffUsername">, {{ row.refund.completion.staffUsername }}</template></span>
            <span
              v-if="row.refund.completion.note"
              data-testid="refund-completion-note"
              class="text-xs break-words text-muted-foreground"
            >{{ row.refund.completion.note }}</span>
          </div>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="`zwrot za ${orderName(row)}`"
            :actions="actionsOf()"
            @select="(_key, trigger) => openCompletion(row, trigger)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="false"
            :later-page="hasPrevious"
            :empty-text="emptyText"
          />
        </template>
      </DataTable>

      <div
        v-if="loaded && (items.length > 0 || hasPrevious)"
        class="border-t border-separator px-4 py-3"
      >
        <ListPager
          :has-previous="hasPrevious"
          :has-next="hasNext"
          :page-number="pageNumber"
          :range="range"
          :total="total"
          @previous="list.goPrevious"
          @next="list.goNext"
        />
      </div>
    </Card>

    <Dialog
      :open="dialogOpen"
      @update:open="onOpenChange"
    >
      <DialogContent
        data-testid="completion-dialog"
        :class="DIALOG_CLASS"
        @open-auto-focus="focusNote"
        @close-auto-focus="onCloseAutoFocus"
      >
        <DialogHeader>
          <DialogTitle>Oznaczyć zwrot płatności za <span class="whitespace-nowrap">{{ selected ? orderName(selected) : "" }}</span> jako wykonany?</DialogTitle>
          <DialogDescription>
            Zwróć {{ selected ? amountOf(selected) : "" }} klientowi poza sklepem, u dostawcy płatności. Tu zapisujesz tylko, że zwrot jest wykonany.
          </DialogDescription>
        </DialogHeader>
        <Alert
          v-if="dialogMessage"
          ref="dialogAlert"
          data-testid="completion-error"
          variant="destructive"
          tabindex="-1"
        >
          <AlertDescription>{{ dialogMessage }}</AlertDescription>
        </Alert>
        <div class="flex flex-col gap-1.5">
          <Label for="completion-note">
            Notatka (opcjonalnie)
          </Label>
          <Input
            id="completion-note"
            ref="noteInput"
            v-model="note"
            data-testid="completion-note"
            :maxlength="utf16MaxLength(NOTE_MAX_LENGTH)"
            :readonly="sending"
            autocomplete="off"
            :aria-invalid="noteError !== null ? 'true' : undefined"
            :aria-describedby="noteError !== null ? 'completion-note-error' : undefined"
            @keydown.enter.prevent="submit()"
          />
          <p
            v-if="noteError"
            id="completion-note-error"
            data-testid="completion-note-error"
            data-form-error
            class="text-sm text-status-danger"
          >
            {{ noteError }}
          </p>
        </div>
        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            data-testid="completion-cancel"
            @click="dismissDialog()"
          >
            Wróć
          </Button>
          <Button
            type="button"
            variant="interface"
            data-testid="completion-submit"
            :aria-disabled="sending ? 'true' : undefined"
            @click="submit()"
          >
            {{ COMPLETE_LABEL }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </div>
</template>
