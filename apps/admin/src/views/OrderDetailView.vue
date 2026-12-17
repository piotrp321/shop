<script setup lang="ts">
import { nameOrRemoved, REMOVED_NAME, valueOrDash } from "@/lib/personalData";
import { utf16MaxLength } from "@/lib/textLimit";
import { useMediaQuery } from "@vueuse/core";
import { CalendarDays, Copy, Image as ImageIcon, Truck } from "lucide-vue-next";
import { computed, nextTick, ref, watch } from "vue";
import { RouterLink, useRoute } from "vue-router";
import { toast } from "vue-sonner";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import UnsavedChangesDialog from "@/components/UnsavedChangesDialog.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Skeleton } from "@/components/ui/skeleton";
import { TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { focusAfterAction } from "@/lib/focus";
import { can } from "@/auth/permissions";
import OrderInvoices from "@/invoices/OrderInvoices.vue";
import type { OrderInvoice } from "@/invoices/useOrderInvoices";
import PaymentStateLabel from "@/orders/PaymentState.vue";
import { thumbnailSources } from "@/products/thumbnail";
import { cancellationReasonLabel, noteRequired, type OrderTransition, statusLabel, transitionLabel } from "@/orders/format";
import OrderNoteForm from "@/orders/OrderNoteForm.vue";
import OrderReturnRequests from "@/orders/OrderReturnRequests.vue";
import OrderReturns from "@/orders/OrderReturns.vue";
import OrderTimeline from "@/orders/OrderTimeline.vue";
import { type OrderChange, type PiecesOfLine, PICKING_PLAN_CHANGED_MESSAGE, type ReturnQuote, useOrderDetail } from "@/orders/useOrderDetail";
import { usePickingPlan } from "@/orders/usePickingPlan";
import WarehouseCombobox from "@/inventory/WarehouseCombobox.vue";
import { useWarehouses } from "@/inventory/warehouses";
import { useOrderPayments } from "@/orders/useOrderPayments";
import { paymentStatusLabel, providerLabel, refundReasonLabel } from "@/payment-refunds/format";
import { formatDate, formatDateTime, formatMoney, formatTime } from "@/prices/format";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import { useAuthStore } from "@/stores/auth";

const route = useRoute();
const auth = useAuthStore();
const seesStock = computed(() => can(auth.staff, "inventory.stock.view"));
const {
  order,
  loading,
  error,
  forbidden,
  notFound,
  notFoundMessage,
  saving,
  actions,
  canCompleteRefund,
  canChangeTrackingNumber,
  canRestockReturn,
  retry,
  changeStatus,
  quoteReturn,
  completeRefund,
  changeTrackingNumber,
  restockReturn,
  addNote,
} = useOrderDetail(() => String(route.params.orderId));
const {
  payments,
  loading: paymentsLoading,
  error: paymentsError,
  forbidden: paymentsForbidden,
  mayHaveBeenPaid,
  retry: retryPayments,
} = useOrderPayments(
  () => String(route.params.orderId),
  () => order.value?.version ?? null,
);
// The picking plan of an order that may still be shipped (docs/features/warehouses/spec.md, R5, R6, P5): read with the
// order, shown in „Kompletacja” and sent as it is shown with the shipment; without it the shipment is not offered.
const {
  lines: planLines,
  loading: planLoading,
  error: planError,
  picking,
  reload: reloadPlan,
} = usePickingPlan(
  () => String(route.params.orderId),
  // The plan is the inventory's (inventory.stock.view, which orders.fulfil requires): without it there is no card.
  () => order.value?.status === "paid" && seesStock.value,
  () => order.value?.version ?? null,
);
// While the plan is read again (after a conflict, a new version or „Spróbuj ponownie”) the old one is not sent.
// The columns of the discount are there when the lines carry one: a code, or an automatic cart discount (R14).
/** „−10%”, „−30,00 zł” of the cart promotion copy, as the order stored it. */
function cartPromotionBenefit(promotion: { kind: "percent" | "amount" | "free_delivery"; value: number | null }, currency: string): string {
  if (promotion.kind === "percent") {
    return `${promotion.value}%`;
  }
  return promotion.value === null ? "" : formatMoney(promotion.value, currency);
}
const hasDiscount = computed(() => order.value?.discount != null || order.value?.cartPromotion != null);
// From 640 px the table has the columns of the unit price (and of the discount); below it the product, the quantity and the value.
const wideLines = useMediaQuery("(min-width: 640px)");
// The label of a row of the sums spans every column but the last one, the value.
const labelSpan = computed(() => (wideLines.value ? (hasDiscount.value ? 5 : 3) : 2));
const planBlocksShipment = computed(() => picking.value === null || planLoading.value);
function lineName(variantId: string): string {
  const line = order.value?.lines.find((candidate) => candidate.variantId === variantId);
  if (line === undefined) {
    return variantId;
  }
  return line.variantLabel ? `${line.productName} (${line.variantLabel})` : line.productName;
}
// The warehouse a return goes back to (P4): required, the first by priority unless the staff member picks another.
const warehouses = useWarehouses();
const restockWarehouseId = ref<string | null>(null);
const restockWarehouseError = ref<string | null>(null);

// The refunds the staff member may mark made and the returns they may restock (the API says whether they may at all,
// `canCompleteRefund` and `canRestockReturn`; the panel only lists the ones still to do).
const cancellationRefundToDo = computed(() => canCompleteRefund.value && order.value?.refund != null && order.value.refund.completedAt === null);
const returnRefundsToDo = computed(() => (canCompleteRefund.value ? (order.value?.returns ?? []).filter((candidate) => candidate.refund.completedAt === null) : []));
const returnsToRestock = computed(() => (canRestockReturn.value ? (order.value?.returns ?? []).filter((candidate) => candidate.restock === null) : []));

// The refunds of payments are completed on their own screen, which only the staff who complete them open.
const seesProducts = computed(() => can(auth.staff, "catalog.products.view"));
const showPaymentRefundsLink = computed(() => can(auth.staff, "finance.refunds.manage"));
// The section „Faktury”: only for the staff who may open the invoices.
const showInvoices = computed(() => can(auth.staff, "finance.invoices.view"));
// The link to the card of the customer: only for an order of a store account (a guest has no card) and for the staff who may open it.
const showCustomerCard = computed(() => order.value?.customerId != null && can(auth.staff, "customers.view"));

// The draft of an internal note is guarded like a form (docs/features/admin-tools/spec.md, N7); it belongs to one order.
const noteDraft = ref("");
const { open: leaveOpen, leave } = useUnsavedChangesGuard(() => noteDraft.value !== "");
watch(
  () => route.params.orderId,
  () => {
    noteDraft.value = "";
  },
);

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const planCard = ref<InstanceType<typeof FormSection> | null>(null);
// The operations of the header of the order: the transitions the API allows and the work to finish (refunds, the tracking number, restocking).
// The refunds and restocks of the returns are the actions in the rows of „Zwroty”.
// The correction of the details (docs/features/order-edit/spec.md): the API says whether this staff member may make it now.
const canEditDetails = computed(() => order.value?.canEditDetails ?? false);
// The e-mail split after its last „@” (the local part with the sign, the domain).
function emailParts(email: string): [string, string] {
  const at = email.lastIndexOf("@") + 1;
  return [email.slice(0, at), email.slice(at)];
}

// The next step of the order (ship, deliver) is the main button, the cancellation a red outline next to it
// (docs/features/admin-design/spec.md, odstępstwo A-02); the other actions stay grey.
function actionVariant(transition: OrderTransition): "interface" | "destructive-outline" | "secondary" {
  if (transition === "cancel") return "destructive-outline";
  return transition === "ship" || transition === "deliver" ? "interface" : "secondary";
}
const hasActions = computed(() => actions.value.length > 0 || cancellationRefundToDo.value || canChangeTrackingNumber.value || canEditDetails.value);
const refundableReturns = computed(() => returnRefundsToDo.value.map((item) => item.returnId));
const restockableReturns = computed(() => returnsToRestock.value.map((item) => item.returnId));
// The documents „Faktury” read, for the corrections of the returns.
const documents = ref<OrderInvoice[] | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);

const title = computed(() => {
  if (order.value) {
    return `Zamówienie ${order.value.number}`;
  }
  if (notFound.value) {
    return "Nie znaleziono zamówienia";
  }
  return error.value ? "Nie udało się wczytać zamówienia" : "Zamówienie";
});
const crumbs = computed(() => [{ label: "Zamówienia", to: { name: "orders" } }, { label: order.value?.number ?? "Zamówienie" }]);
const showSkeleton = computed(() => order.value === null && loading.value && error.value === null && !notFound.value);

function elementOf(target: { $el: unknown } | null): HTMLElement | undefined {
  return (target?.$el as HTMLElement | undefined) ?? undefined;
}

// After a retry the button is gone when it worked, so the focus goes to the H1; when it failed again the button stays.
async function retryLoad(): Promise<void> {
  const trigger = elementOf(retryButton.value) ?? null;
  await retry();
  await nextTick();
  focusAfterAction(trigger, header.value?.heading ?? null);
}

// ---- Copying the payment id -------------------------------------------------------------------------------------

const COPIED = "Skopiowano";
const NOT_COPIED = "Nie udało się skopiować – zaznacz identyfikator ręcznie";
const paymentIdElement = ref<HTMLElement | null>(null);
const copyStatus = ref("");

async function copyPaymentId(): Promise<void> {
  const id = order.value?.paymentId;
  if (!id) {
    return;
  }
  try {
    // A missing clipboard (an insecure page) throws here as a refusal does.
    await navigator.clipboard.writeText(id);
    copyStatus.value = COPIED;
  } catch {
    copyStatus.value = NOT_COPIED;
    selectPaymentId();
  }
}

// Leaves the id selected, so that the staff member can copy it with the keyboard.
function selectPaymentId(): void {
  const element = paymentIdElement.value;
  const selection = window.getSelection();
  if (element === null || selection === null) {
    return;
  }
  const range = document.createRange();
  range.selectNodeContents(element);
  selection.removeAllRanges();
  selection.addRange(range);
}

// ---- The window of a change -------------------------------------------------------------------------------------

// A change of the status, the completion of a refund (of the return `returnId`, of the cancellation with null) or the
// restock of a return, with a one-line note; `sequence` is the number of the return the window names.
type Pending =
  | { kind: "status"; transition: OrderTransition }
  | { kind: "refund"; returnId: null }
  | { kind: "refund"; returnId: string; sequence: number }
  | { kind: "restock"; returnId: string; sequence: number };
const CANCEL_PAYMENT_WARNING = "Klient mógł już zapłacić. Po anulowaniu wpłatę trzeba będzie zwrócić.";
const DIALOG_CLASS = "max-h-[calc(100dvh-2rem)] max-w-none overflow-y-auto sm:max-w-none";
const REFUND_LABEL = "Oznacz zwrot jako wykonany";

const dialogOpen = ref(false);
// What the window is about; it stays after the window closes, so that the title does not go empty while it fades.
const pending = ref<Pending | null>(null);
const note = ref("");
const noteError = ref<string | null>(null);
// The tracking number of a shipment, the one field the window of „Oznacz jako wysłane” has besides the note.
const trackingNumber = ref("");
const trackingNumberError = ref<string | null>(null);
// The pieces of each line, in the order of the lines, as the staff member typed them: the returned ones for a return,
// the ones fit for sale for a restock.
const pieces = ref<(string | number)[]>([]);
const pieceErrors = ref<(string | null)[]>([]);
// The refund of the pieces typed, as the API counts it (F8 of docs/features/invoicing/spec.md): the panel counts no money.
const quote = ref<{ state: "idle" | "loading" } | { state: "quoted"; amount: number; currency: string; dueAt: string } | { state: "error"; message: string }>({
  state: "idle",
});
// Counts the questions about the refund: only the answer to the newest one is shown.
let quoteRequest = 0;
let quoteTimer: ReturnType<typeof setTimeout> | undefined;
const QUOTE_DELAY_MS = 300;
const DELIVERY_NOTE = "Koszt dostawy wraca tylko przy zwrocie wszystkich sztuk.";
const dialogMessage = ref<string | null>(null);
// After a conflict the order is reloaded and the page, not the dialog, says what happened.
const conflict = ref<string | null>(null);
// Counts the openings and closings: an answer reaches only the window it was sent from.
let session = 0;
// True from the moment the change leaves this window until the API answers: the window cannot be dismissed and its fields take
// no typing (D3, D7: no timeout of our own, the way out of a save that gets no answer is Back of the browser).
const statusSending = ref(false);
// The button that opened the window, and where the focus goes when it has closed.
let opener: HTMLElement | null = null;
let afterClose: "done" | "conflict" | null = null;

const noteInput = ref<InstanceType<typeof Input> | null>(null);
const trackingNumberInput = ref<InstanceType<typeof Input> | null>(null);
const changeAlert = ref<InstanceType<typeof Alert> | null>(null);
const conflictAlert = ref<InstanceType<typeof Alert> | null>(null);

// A window title is the text around the order number, so that the template keeps the number in one unbreakable element.
interface TitleParts {
  before: string;
  after: string;
}

const dialogTitle = computed<TitleParts>(() => {
  const current = pending.value;
  if (current === null) {
    return { before: "", after: "" };
  }
  if (current.kind === "refund") {
    return current.returnId === null
      ? { before: "Oznaczyć zwrot pieniędzy za ", after: " jako wykonany?" }
      : { before: `Oznaczyć zwrot pieniędzy za zwrot ${current.sequence} zamówienia `, after: " jako wykonany?" };
  }
  if (current.kind === "restock") {
    return { before: `Przyjąć na stan towar zwrotu ${current.sequence} zamówienia `, after: "?" };
  }
  switch (current.transition) {
    case "cancel":
      return { before: "Anulować zamówienie ", after: "?" };
    case "ship":
      return { before: "Oznaczyć zamówienie ", after: " jako wysłane?" };
    case "deliver":
      return { before: "Oznaczyć zamówienie ", after: " jako dostarczone?" };
    case "return":
      return { before: "Przyjąć zwrot zamówienia ", after: "?" };
    default:
      return { before: `${transitionLabel(current.transition)}: `, after: "?" };
  }
});
const submitLabel = computed(() => {
  switch (pending.value?.kind) {
    case "status":
      return transitionLabel(pending.value.transition);
    case "restock":
      return "Przyjmij na stan";
    default:
      return REFUND_LABEL;
  }
});
const destructive = computed(() => pending.value?.kind === "status" && (pending.value.transition === "cancel" || pending.value.transition === "return"));
const required = computed(() => pending.value?.kind === "status" && noteRequired(pending.value.transition));
const shipping = computed(() => pending.value?.kind === "status" && pending.value.transition === "ship");
const restocking = computed(() => pending.value?.kind === "restock");
const returning = computed(() => pending.value?.kind === "status" && pending.value.transition === "return");
// The window asks for the pieces of each line: the returned ones (a return) or the ones fit for sale (a restock).
const askingPieces = computed(() => restocking.value || returning.value);
const pieceIdPrefix = computed(() => (restocking.value ? "restock" : "return"));
// The lines the window asks about, with the most pieces each takes: the ones that may still come back for a return,
// the pieces of the chosen return for a restock. A line with none is left out (the API takes a missing line as 0).
interface PieceLine {
  variantId: string;
  name: string;
  most: number;
  hint: string;
}
const pieceLines = computed<PieceLine[]>(() => {
  const current = pending.value;
  const lines = order.value?.lines ?? [];
  const name = (line: (typeof lines)[number]): string => (line.variantLabel ? `${line.productName} (${line.variantLabel})` : line.productName);
  if (current?.kind === "restock") {
    const chosen = order.value?.returns.find((candidate) => candidate.returnId === current.returnId);
    return lines.flatMap((line) => {
      const most = chosen?.lines.find((returned) => returned.variantId === line.variantId)?.quantity ?? 0;
      return most > 0 ? [{ variantId: line.variantId, name: name(line), most, hint: `z ${most} zwróconych szt.` }] : [];
    });
  }
  return lines.flatMap((line) =>
    line.returnableQuantity > 0
      ? [{ variantId: line.variantId, name: name(line), most: line.returnableQuantity, hint: `z ${line.returnableQuantity} szt. do zwrotu` }]
      : [],
  );
});
// What the change in the window does besides the status, as the API says (never counted here): the refund with its due
// date, the email to the customer, the stock released and the invoice.
const effects = computed(() => {
  const current = pending.value;
  return current?.kind === "status" ? (order.value?.transitionEffects.find((candidate) => candidate.transition === current.transition) ?? null) : null;
});
// Cancelling a new order does not wait for a late webhook the way an expiry does: the effects of the API know no payment
// yet, so the window warns while one is in progress, paid or not known.
const cancelPaymentWarning = computed(
  () => pending.value?.kind === "status" && pending.value.transition === "cancel" && order.value?.status === "new" && mayHaveBeenPaid.value,
);
// The limit of the API; the hint and both fields take it from here.
const TRACKING_MAX_LENGTH = 40;
const TRACKING_HINT = `Litery, cyfry i myślniki, do ${TRACKING_MAX_LENGTH} znaków`;

// The screen moves to another order (Back, a link): the window and the conflict were about the one it left.
watch(
  () => route.params.orderId,
  () => {
    conflict.value = null;
    afterClose = null;
    // The panel closes the windows of the order it left, whatever they were sending: the answer is dropped by the session.
    statusSending.value = false;
    trackingSending.value = false;
    closeDialog();
    trackingOpener = null;
    closeTracking();
  },
);

function closeDialog(): void {
  session++;
  dialogOpen.value = false;
  clearTimeout(quoteTimer);
  quoteTimer = undefined;
  quoteRequest++;
}

// The staff member closes the window (Escape, a click outside, „Wróć”, „Zamknij”): not while its change is on the way.
function dismissDialog(): void {
  if (!statusSending.value) {
    closeDialog();
  }
}

function onOpenChange(open: boolean): void {
  if (!open) {
    dismissDialog();
  }
}

function open(next: Pending, trigger: EventTarget | null): void {
  session++;
  opener = trigger instanceof HTMLElement ? trigger : null;
  afterClose = null;
  pending.value = next;
  note.value = "";
  noteError.value = null;
  trackingNumber.value = "";
  trackingNumberError.value = null;
  const lines = pieceLines.value;
  const isReturn = next.kind === "status" && next.transition === "return";
  // A return starts from every piece still to return (the usual return of the rest of the order); a restock from 0
  // for every line, so that the staff member types what they checked.
  pieces.value = lines.map((line) => (isReturn ? String(line.most) : "0"));
  pieceErrors.value = lines.map(() => null);
  restockWarehouseId.value = null;
  restockWarehouseError.value = null;
  dialogMessage.value = null;
  quote.value = { state: "idle" };
  dialogOpen.value = true;
  if (isReturn) {
    void askQuote();
  }
  if (next.kind === "restock") {
    void loadRestockWarehouses();
  }
}

// „Spróbuj ponownie” of the plan and of the warehouses: the button goes while the list is read, so the focus goes back
// to it when the read failed again, else to the heading of the plan or to the field „Magazyn” (never to the body).
async function retryPlan(): Promise<void> {
  await reloadPlan();
  await nextTick();
  focusAfterAction(document.getElementById("picking-plan-retry"), planCard.value?.heading ?? null);
}

async function retryRestockWarehouses(): Promise<void> {
  await loadRestockWarehouses();
  await nextTick();
  focusAfterAction(document.getElementById("restock-warehouses-retry"), document.getElementById("restock-warehouse"));
}

async function loadRestockWarehouses(): Promise<void> {
  const openedIn = session;
  await warehouses.load();
  if (openedIn === session && restockWarehouseId.value === null) {
    restockWarehouseId.value = warehouses.items.value[0]?.warehouseId ?? null;
  }
}

function restockField(index: number): HTMLElement | null {
  return document.getElementById(`${pieceIdPrefix.value}-quantity-${index}`);
}

// The staff member changed the pieces of a return: the refund is asked again once they stop typing.
function onPiecesInput(): void {
  if (!returning.value) {
    return;
  }
  clearTimeout(quoteTimer);
  quoteRequest++;
  quote.value = { state: "loading" };
  quoteTimer = setTimeout(() => void askQuote(), QUOTE_DELAY_MS);
}

async function askQuote(): Promise<void> {
  quoteTimer = undefined;
  const request = ++quoteRequest;
  pieceErrors.value = pieceErrors.value.map(() => null);
  const lines = piecesOfLines();
  if (lines === null) {
    quote.value = { state: "error", message: "Popraw liczby sztuk, a policzymy kwotę zwrotu." };
    return;
  }
  quote.value = { state: "loading" };
  const answer: ReturnQuote = await quoteReturn(lines);
  if (request !== quoteRequest) {
    return;
  }
  switch (answer.status) {
    case "quoted":
      quote.value = { state: "quoted", amount: answer.amount, currency: answer.currency, dueAt: answer.dueAt };
      break;
    case "invalid":
      applyPieceErrors(answer.fields);
      quote.value = { state: "error", message: answer.message ?? "Popraw liczby sztuk, a policzymy kwotę zwrotu." };
      break;
    case "failed":
      quote.value = { state: "error", message: answer.message };
      break;
  }
}

// A 422 of the API at `lines[i].quantity` or `lines[i].variantId` is the error of the field of the i-th line: the
// window sends the lines it asks about, in their order.
function applyPieceErrors(fields: Partial<Record<string, string>>): void {
  for (const [path, message] of Object.entries(fields)) {
    const index = /^lines\[(\d+)\]\./.exec(path)?.[1];
    if (index !== undefined && Number(index) < pieceErrors.value.length) {
      pieceErrors.value[Number(index)] = message ?? null;
    }
  }
}

// The window opens on its first field, however it was opened: the pieces of the first line for a restock and a return, else the note.
function focusNote(event: Event): void {
  event.preventDefault();
  if (askingPieces.value && pieces.value.length > 0) {
    restockField(0)?.focus();
  } else {
    elementOf(noteInput.value)?.focus();
  }
}

// The focus never falls to the body: after a change to the heading of the card that took the button's place, after the
// conflict to its message, after „Wróć” or Escape back to the button that opened the window.
function onCloseAutoFocus(event: Event): void {
  event.preventDefault();
  const mode = afterClose;
  const trigger = opener;
  afterClose = null;
  opener = null;
  void nextTick(() => {
    if (mode === "conflict") {
      elementOf(conflictAlert.value)?.focus();
    } else if (mode === "done") {
      focusDoneTarget();
    } else {
      focusAfterAction(trigger, header.value?.heading ?? null);
    }
  });
}

// The operations of the header have a new set of buttons (or none): the focus goes to the H1 of the order, right above them.
function focusDoneTarget(): void {
  header.value?.focus();
}

async function focusProblem(): Promise<void> {
  await nextTick();
  const firstQuantity = pieceErrors.value.findIndex((message) => message !== null);
  if (restockWarehouseError.value !== null) {
    document.getElementById("restock-warehouse")?.focus();
  } else if (firstQuantity >= 0) {
    restockField(firstQuantity)?.focus();
  } else if (noteError.value !== null) {
    elementOf(noteInput.value)?.focus();
  } else if (trackingNumberError.value !== null) {
    elementOf(trackingNumberInput.value)?.focus();
  } else {
    elementOf(changeAlert.value)?.focus();
  }
}

async function submit(): Promise<void> {
  const current = pending.value;
  if (current === null || !dialogOpen.value || saving.value) {
    return;
  }
  noteError.value = null;
  trackingNumberError.value = null;
  pieceErrors.value = pieceErrors.value.map(() => null);
  restockWarehouseError.value = null;
  dialogMessage.value = null;
  // The refund of the pieces typed last is asked now rather than dropped: the window stays open when the change is
  // refused, and the answer is dropped with the window when it is not.
  if (quoteTimer !== undefined) {
    clearTimeout(quoteTimer);
    void askQuote();
  }
  const lines = askingPieces.value ? piecesOfLines() : [];
  if (current.kind === "restock" && restockWarehouseId.value === null) {
    restockWarehouseError.value = "Wybierz magazyn, na który wraca towar.";
  }
  if (lines === null || restockWarehouseError.value !== null) {
    void focusProblem();
    return;
  }
  const sentFrom = session;
  statusSending.value = true;
  const result = await send(current, lines);
  if (sentFrom !== session) {
    return;
  }
  statusSending.value = false;
  applyResult(result, current);
}

function send(current: Pending, lines: PiecesOfLine[]): Promise<OrderChange> {
  switch (current.kind) {
    case "status":
      return changeStatus(current.transition, note.value, trackingNumber.value, picking.value, current.transition === "return" ? lines : null);
    case "restock":
      return restockReturn(current.returnId, lines, note.value, restockWarehouseId.value ?? "");
    default:
      return completeRefund(current.returnId, note.value);
  }
}

// The pieces of each line as whole numbers from 0 to the most the line takes, or null with the errors at the fields.
// Only the form of the number is checked here; whether the order may take the return or the restock is the API's.
function piecesOfLines(): PiecesOfLine[] | null {
  const lines = pieceLines.value;
  let valid = true;
  const sent = lines.map((line, index) => {
    const typed = String(pieces.value[index] ?? "").trim();
    const quantity = /^\d+$/.test(typed) ? Number(typed) : Number.NaN;
    const most = line.most;
    if (!(quantity <= most)) {
      pieceErrors.value[index] = `Wpisz liczbę sztuk od 0 do ${most}.`;
      valid = false;
    }
    return { variantId: line.variantId, quantity };
  });
  return valid ? sent : null;
}

function successMessage(sent: Pending): string {
  switch (sent.kind) {
    case "refund":
      return "Zwrot oznaczony jako wykonany.";
    case "restock":
      return "Towar przyjęty na stan.";
    default: {
      const changed = `Status zamówienia zmieniony: ${statusName(order.value?.status)}.`;
      const refund = order.value?.returns.at(-1)?.refund;
      // The refund of a return is the one of the newest return the API answered with, whatever the window showed before.
      return sent.kind === "status" && sent.transition === "return" && refund
        ? `${changed} Kwota zwrotu: ${formatMoney(refund.amount, refund.currency)}.`
        : changed;
    }
  }
}

function applyResult(result: OrderChange, sent: Pending): void {
  switch (result.status) {
    case "saved":
      conflict.value = null;
      afterClose = "done";
      // The order is the one the API answered with, so the name of the status is the API's (an unknown one as it came).
      toast.success(successMessage(sent));
      closeDialog();
      break;
    case "conflict":
      conflict.value = result.message;
      afterClose = "conflict";
      closeDialog();
      // The order is the same, the stock of its warehouses is not: the plan is read again as well.
      if (result.message === PICKING_PLAN_CHANGED_MESSAGE) {
        void reloadPlan();
      }
      break;
    case "invalid":
      noteError.value = result.fields.note ?? null;
      trackingNumberError.value = result.fields.trackingNumber ?? null;
      applyPieceErrors(result.fields);
      dialogMessage.value = result.message;
      void focusProblem();
      break;
    case "failed":
      dialogMessage.value = result.message;
      void focusProblem();
      break;
    case "ignored":
      closeDialog();
      break;
  }
}

// ---- The window of the tracking number -----------------------------------------------------------------------------

// Adds, corrects or removes the number of a shipped or delivered order. A refusal (422 at the field, 409, 403) stays in
// the window, which is a live region, so that whoever corrects the number reads why it was not saved.
const trackingOpen = ref(false);
const trackingValue = ref("");
const trackingError = ref<string | null>(null);
const trackingMessage = ref<string | null>(null);
// Whether the order had a number when the window opened: the title and the buttons keep their words while it answers.
const trackingHadNumber = ref(false);
let trackingSession = 0;
// Like `statusSending`, for the window of the number.
const trackingSending = ref(false);
let trackingOpener: HTMLElement | null = null;

const trackingInput = ref<InstanceType<typeof Input> | null>(null);
const trackingAlert = ref<InstanceType<typeof Alert> | null>(null);

const hasNumber = computed(() => order.value?.shipment != null);
const trackingActionLabel = computed(() => (hasNumber.value ? "Zmień numer przesyłki" : "Dodaj numer przesyłki"));
const trackingTitle = computed<TitleParts>(() => ({ before: `${trackingHadNumber.value ? "Zmienić" : "Dodać"} numer przesyłki zamówienia `, after: "?" }));

function closeTracking(): void {
  trackingSession++;
  trackingOpen.value = false;
}

function dismissTracking(): void {
  if (!trackingSending.value) {
    closeTracking();
  }
}

function onTrackingOpenChange(open: boolean): void {
  if (!open) {
    dismissTracking();
  }
}

function openTracking(trigger: EventTarget | null): void {
  trackingSession++;
  trackingOpener = trigger instanceof HTMLElement ? trigger : null;
  trackingHadNumber.value = hasNumber.value;
  trackingValue.value = order.value?.shipment?.trackingNumber ?? "";
  trackingError.value = null;
  trackingMessage.value = null;
  trackingOpen.value = true;
}

function focusTrackingNumber(event: Event): void {
  event.preventDefault();
  elementOf(trackingInput.value)?.focus();
}

// The focus goes back to the action that opened the window, and to the heading of its card when that action is gone.
function onTrackingCloseAutoFocus(event: Event): void {
  event.preventDefault();
  const trigger = trackingOpener;
  trackingOpener = null;
  void nextTick(() => focusAfterAction(trigger, header.value?.heading ?? null));
}

async function focusTrackingProblem(): Promise<void> {
  await nextTick();
  elementOf(trackingError.value !== null ? trackingInput.value : trackingAlert.value)?.focus();
}

async function submitTracking(): Promise<void> {
  if (!trackingOpen.value || saving.value) {
    return;
  }
  trackingError.value = null;
  trackingMessage.value = null;
  const sentFrom = trackingSession;
  trackingSending.value = true;
  const result = await changeTrackingNumber(trackingValue.value);
  if (sentFrom !== trackingSession) {
    return;
  }
  trackingSending.value = false;
  switch (result.status) {
    case "saved":
      toast.success(hasNumber.value ? "Numer przesyłki zapisany." : "Numer przesyłki usunięty.");
      closeTracking();
      break;
    case "invalid":
      trackingError.value = result.fields.trackingNumber ?? null;
      trackingMessage.value = result.message;
      void focusTrackingProblem();
      break;
    case "conflict":
    case "failed":
      trackingMessage.value = result.message;
      void focusTrackingProblem();
      break;
    case "ignored":
      closeTracking();
      break;
  }
}

function statusName(status: string | undefined): string {
  return status === undefined ? "" : statusLabel(status as never).label || status;
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      :title="title"
      :crumbs="crumbs"
    />

    <Alert
      v-if="notFound"
      data-testid="not-found"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ notFoundMessage }}</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink
            data-testid="to-list"
            :to="{ name: 'orders' }"
          >
            Wróć do listy zamówień
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>

    <Alert
      v-if="error"
      data-testid="order-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          v-if="!forbidden"
          ref="retryButton"
          type="button"
          variant="outline"
          size="sm"
          data-testid="retry"
          @click="retryLoad"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>

    <Alert
      v-if="conflict"
      ref="conflictAlert"
      data-testid="conflict"
      tabindex="-1"
    >
      <AlertDescription>{{ conflict }}</AlertDescription>
    </Alert>

    <Skeleton
      v-if="showSkeleton"
      data-testid="order-loading"
      class="h-80 w-full"
    />

    <!-- The grid of Paces from 1024 px: the main column of three quarters on the left, the side cards on the right. Below
         that one column with the main one first, which is the order of the source (and of Tab). -->
    <div
      v-if="order"
      class="grid gap-3 lg:grid-cols-4 lg:items-start"
    >
      <div
        data-testid="order-main"
        class="flex min-w-0 flex-col gap-3 lg:col-span-3"
      >
        <section
          aria-labelledby="order-summary-heading"
          data-testid="order-summary"
          class="flex flex-col rounded-lg bg-card text-card-foreground"
        >
          <!-- The header of the order of Paces: the moment of placement, the badges of the payment and the status, the
               operations the API allows on the right. -->
          <div class="block items-start border-b border-separator p-5 md:flex md:p-7.5">
            <div class="min-w-0">
              <p
                data-testid="placed-at"
                class="mb-5 flex items-center gap-1 text-muted-foreground"
              >
                <CalendarDays
                  class="size-4"
                  aria-hidden="true"
                />
                {{ formatDate(order.placedAt) }}
                <small>{{ formatTime(order.placedAt) }}</small>
              </p>
              <div class="flex flex-wrap items-center gap-1">
                <span data-testid="payment-state"><PaymentStateLabel :state="order.paymentState" /></span>
                <Badge
                  data-testid="status"
                  :variant="statusLabel(order.status).variant"
                >
                  <Truck
                    class="size-3.5"
                    aria-hidden="true"
                  />
                  {{ statusLabel(order.status).label }}
                </Badge>
              </div>
            </div>
            <div
              v-if="hasActions"
              data-testid="actions"
              role="group"
              aria-label="Akcje"
              class="mt-4 flex flex-wrap gap-1 md:ms-auto md:mt-0 md:max-w-[60%] md:justify-end"
            >
              <Button
                v-for="action in actions"
                :key="action.transition"
                type="button"
                :variant="actionVariant(action.transition)"
                :data-testid="`action-${action.transition}`"
                :disabled="action.transition === 'ship' && planBlocksShipment"
                @click="open({ kind: 'status', transition: action.transition }, $event.currentTarget)"
              >
                {{ action.label }}
              </Button>
              <Button
                v-if="cancellationRefundToDo"
                type="button"
                variant="secondary"
                data-testid="complete-refund"
                @click="open({ kind: 'refund', returnId: null }, $event.currentTarget)"
              >
                {{ REFUND_LABEL }}
              </Button>
              <Button
                v-if="canChangeTrackingNumber"
                type="button"
                variant="secondary"
                data-testid="change-tracking-number"
                @click="openTracking($event.currentTarget)"
              >
                {{ trackingActionLabel }}
              </Button>
              <Button
                v-if="canEditDetails && order"
                as-child
                variant="secondary"
              >
                <RouterLink
                  data-testid="edit-details"
                  :to="{ name: 'order-details-edit', params: { orderId: order.orderId } }"
                >
                  Edytuj dane
                </RouterLink>
              </Button>
            </div>
          </div>
          <div class="flex flex-col gap-4 p-5 md:px-7.5">
            <h2
              id="order-summary-heading"
              ref="summaryHeading"
              tabindex="-1"
              class="text-base font-semibold text-heading"
            >
              Pozycje
            </h2>
            <div
              role="region"
              aria-label="Pozycje zamówienia"
              tabindex="0"
              class="overflow-x-auto"
            >
              <table
                data-testid="lines"
                class="w-full border border-separator text-sm [&_td]:border [&_td]:border-separator [&_th]:border [&_th]:border-separator"
              >
                <TableHeader class="bg-table-head">
                  <TableRow class="hover:bg-transparent">
                    <TableHead class="px-2 text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase">
                      Produkt
                    </TableHead>
                    <TableHead class="px-2 text-right text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase">
                      Ilość
                    </TableHead>
                    <TableHead class="hidden px-2 text-right text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase sm:table-cell">
                      Cena brutto
                    </TableHead>
                    <TableHead
                      v-if="hasDiscount"
                      class="hidden px-2 text-right text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase sm:table-cell"
                    >
                      Wartość przed rabatem
                    </TableHead>
                    <TableHead
                      v-if="hasDiscount"
                      class="hidden px-2 text-right text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase sm:table-cell"
                    >
                      Rabat
                    </TableHead>
                    <TableHead class="px-2 text-right text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase">
                      {{ hasDiscount ? "Wartość po rabacie" : "Wartość brutto" }}
                    </TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  <TableRow
                    v-for="line in order.lines"
                    :key="line.variantId"
                    data-testid="line-row"
                  >
                    <TableCell class="px-2 py-3 whitespace-normal">
                      <div class="flex items-start gap-3">
                        <img
                          v-if="line.image && thumbnailSources(line.image.variants)"
                          data-testid="line-image"
                          class="size-9 shrink-0 rounded-md object-cover"
                          :src="thumbnailSources(line.image.variants)!.src"
                          :srcset="thumbnailSources(line.image.variants)!.srcset"
                          sizes="36px"
                          width="36"
                          height="36"
                          :alt="line.image.alt"
                        >
                        <span
                          v-else
                          data-testid="line-image-placeholder"
                          class="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
                        >
                          <ImageIcon
                            class="size-4"
                            aria-hidden="true"
                          />
                        </span>
                        <div class="min-w-0">
                          <RouterLink
                            v-if="seesProducts"
                            data-testid="line-name"
                            class="rounded-sm font-semibold break-words hover:text-primary hover:underline"
                            :to="{ name: 'product', params: { id: line.productId } }"
                          >{{ line.productName }}</RouterLink>
                          <span
                            v-else
                            data-testid="line-name"
                            class="font-semibold break-words"
                          >{{ line.productName }}</span>
                          <span
                            v-if="line.variantLabel"
                            class="text-muted-foreground"
                          > ({{ line.variantLabel }})</span>
                          <div
                            v-if="line.sku"
                            data-testid="line-sku"
                            class="text-xs text-muted-foreground"
                          >
                            SKU: {{ line.sku }}
                          </div>
                          <div
                            v-if="line.promotion"
                            data-testid="line-promotion"
                            class="text-xs text-muted-foreground"
                          >
                            Promocja „{{ line.promotion.name }}”: −{{ line.promotion.percentOff !== null ? `${line.promotion.percentOff}%` : formatMoney(line.promotion.amountOff ?? 0, order.totals.currency) }} od ceny katalogowej
                            {{ formatMoney(line.promotion.regularUnitGross, order.totals.currency) }}
                          </div>
                          <div
                            v-if="line.returnedQuantity !== null"
                            data-testid="line-returned"
                            class="text-xs text-muted-foreground"
                          >
                            Zwrócono: {{ line.returnedQuantity }} z {{ line.quantity }}
                          </div>
                          <div
                            v-if="line.restockedQuantity !== null"
                            data-testid="line-restocked"
                            class="text-xs text-muted-foreground"
                          >
                            Przyjęto na stan: {{ line.restockedQuantity }} z {{ line.quantity }}
                          </div>
                          <div class="mt-1 flex flex-col text-xs text-muted-foreground sm:hidden">
                            <span data-testid="line-meta-unit">Cena brutto: {{ formatMoney(line.unitGross, order.totals.currency) }}</span>
                            <template v-if="hasDiscount">
                              <span data-testid="line-meta-before-discount">Wartość przed rabatem: {{ formatMoney(line.grossBeforeDiscount, order.totals.currency) }}</span>
                              <span data-testid="line-meta-discount">Rabat: {{ line.discountGross === 0 ? "—" : `−${formatMoney(line.discountGross, order.totals.currency)}` }}</span>
                            </template>
                          </div>
                        </div>
                      </div>
                    </TableCell>
                    <TableCell class="px-2 py-3 text-right tabular-nums">
                      <span data-testid="line-quantity">{{ line.quantity }}</span>
                    </TableCell>
                    <TableCell class="hidden px-2 py-3 text-right whitespace-nowrap tabular-nums sm:table-cell">
                      {{ formatMoney(line.unitGross, order.totals.currency) }}
                    </TableCell>
                    <TableCell
                      v-if="hasDiscount"
                      class="hidden px-2 py-3 text-right whitespace-nowrap tabular-nums sm:table-cell"
                    >
                      <span data-testid="line-gross-before-discount">{{ formatMoney(line.grossBeforeDiscount, order.totals.currency) }}</span>
                    </TableCell>
                    <TableCell
                      v-if="hasDiscount"
                      class="hidden px-2 py-3 text-right whitespace-nowrap tabular-nums sm:table-cell"
                    >
                      <span data-testid="line-discount">{{ line.discountGross === 0 ? "—" : `−${formatMoney(line.discountGross, order.totals.currency)}` }}</span>
                    </TableCell>
                    <TableCell class="px-2 py-3 text-right font-semibold whitespace-nowrap tabular-nums">
                      <span data-testid="line-gross">{{ formatMoney(line.lineGross, order.totals.currency) }}</span>
                    </TableCell>
                  </TableRow>
                </TableBody>
                <!-- The rows of the sums of Paces under the lines: what the API sent, the panel adds nothing up. -->
                <tfoot data-testid="totals">
                  <tr
                    v-if="order.cartPromotion"
                    data-testid="cart-promotion-line"
                  >
                    <td
                      :colspan="labelSpan"
                      class="px-4 py-3 text-right font-medium whitespace-normal text-heading"
                    >
                      Promocja koszykowa „{{ order.cartPromotion.name }}” ({{ cartPromotionBenefit(order.cartPromotion, order.totals.currency) }})
                    </td>
                    <td class="px-2 py-3 text-right font-semibold whitespace-nowrap text-status-danger tabular-nums">
                      −{{ formatMoney(order.cartPromotion.amountGross ?? 0, order.totals.currency) }}
                    </td>
                  </tr>
                  <tr
                    v-if="order.discount"
                    data-testid="discount-line"
                  >
                    <td
                      :colspan="labelSpan"
                      class="px-4 py-3 text-right font-medium whitespace-normal text-heading"
                    >
                      Kod {{ order.discount.code }}
                    </td>
                    <td class="px-2 py-3 text-right font-semibold whitespace-nowrap text-status-danger tabular-nums">
                      −{{ formatMoney(order.discount.amountGross, order.totals.currency) }}
                    </td>
                  </tr>
                  <tr
                    v-if="order.delivery"
                    data-testid="delivery-line"
                  >
                    <td
                      :colspan="labelSpan"
                      class="px-4 py-3 text-right font-medium whitespace-normal wrap-anywhere text-heading"
                    >
                      Dostawa ({{ order.delivery.methodName }})
                    </td>
                    <td class="px-2 py-3 text-right whitespace-nowrap tabular-nums">
                      {{ formatMoney(order.delivery.gross, order.totals.currency) }}
                    </td>
                  </tr>
                  <tr
                    v-if="order.freeDelivery"
                    data-testid="free-delivery-line"
                  >
                    <td
                      :colspan="labelSpan + 1"
                      class="px-4 py-3 text-right font-medium whitespace-normal wrap-anywhere text-heading"
                    >
                      Darmowa dostawa: promocja „{{ order.freeDelivery.name }}”
                    </td>
                  </tr>
                  <tr data-testid="net-line">
                    <td
                      :colspan="labelSpan"
                      class="px-4 py-3 text-right font-medium text-heading"
                    >
                      Netto
                    </td>
                    <td class="px-2 py-3 text-right whitespace-nowrap tabular-nums">
                      {{ formatMoney(order.totals.net, order.totals.currency) }}
                    </td>
                  </tr>
                  <tr data-testid="vat-line">
                    <td
                      :colspan="labelSpan"
                      class="px-4 py-3 text-right font-medium text-heading"
                    >
                      VAT
                    </td>
                    <td class="px-2 py-3 text-right whitespace-nowrap tabular-nums">
                      {{ formatMoney(order.totals.vat, order.totals.currency) }}
                    </td>
                  </tr>
                  <tr>
                    <td
                      :colspan="labelSpan"
                      class="px-4 py-3 text-right font-bold text-heading uppercase"
                    >
                      {{ hasDiscount ? "Razem brutto po rabacie" : "Razem brutto" }}
                    </td>
                    <td
                      data-testid="total-gross"
                      class="bg-background px-2 py-3 text-right font-bold whitespace-nowrap text-heading tabular-nums"
                    >
                      {{ formatMoney(order.totals.gross, order.totals.currency) }}
                    </td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </div>
        </section>

        <FormSection
          v-if="order.status === 'paid' && seesStock"
          ref="planCard"
          title="Kompletacja"
          data-testid="picking-plan"
        >
          <p class="mb-3 text-sm text-muted-foreground">
            Z tych magazynów pobierz towar do wysyłki. „Oznacz jako wysłane” zdejmuje sztuki dokładnie według tego planu.
          </p>
          <Skeleton
            v-if="planLoading && planLines === null"
            data-testid="picking-plan-loading"
            class="h-16 w-full"
          />
          <Alert
            v-else-if="planError"
            data-testid="picking-plan-error"
            variant="destructive"
          >
            <AlertDescription class="flex flex-wrap items-center gap-2">
              {{ planError }}
              <Button
                id="picking-plan-retry"
                type="button"
                variant="outline"
                size="sm"
                data-testid="picking-plan-retry"
                @click="retryPlan()"
              >
                Spróbuj ponownie
              </Button>
            </AlertDescription>
          </Alert>
          <ul
            v-else-if="planLines"
            class="flex flex-col gap-3"
            aria-live="polite"
          >
            <li
              v-for="line in planLines"
              :key="line.variantId"
              data-testid="picking-plan-line"
              class="text-sm"
            >
              <span class="font-semibold break-words">{{ lineName(line.variantId) }}</span>
              <span class="tabular-nums"> – {{ line.quantity }} szt.</span>
              <ul
                v-if="line.warehouses.length > 0"
                class="mt-1 ml-4 list-disc"
              >
                <li
                  v-for="part in line.warehouses"
                  :key="part.warehouseId"
                  data-testid="picking-plan-warehouse"
                  class="wrap-anywhere"
                >
                  {{ part.code }} — {{ part.name }}: <span class="tabular-nums">{{ part.quantity }} szt.</span>
                </li>
              </ul>
              <p
                v-else
                data-testid="picking-plan-empty"
                class="mt-1 text-status-danger"
              >
                Brak w magazynach.
              </p>
            </li>
          </ul>
        </FormSection>

        <FormSection
          title="Historia"
        >
          <OrderTimeline
            :timeline="order.timeline"
            :lines="order.lines"
            :returns="order.returns"
          />
          <OrderNoteForm
            v-model="noteDraft"
            class="mt-6"
            :busy="saving"
            :submit="addNote"
          />
        </FormSection>

        <FormSection
          v-if="order.refund"
          title="Zwrot pieniędzy za anulowanie"
          data-testid="refund"
        >
          <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm">
            <dt class="text-muted-foreground">
              Kwota
            </dt>
            <dd
              data-testid="refund-amount"
              class="min-w-0 tabular-nums"
            >
              {{ formatMoney(order.refund.amount, order.refund.currency) }}
            </dd>
            <dt class="text-muted-foreground">
              Termin
            </dt>
            <dd class="flex min-w-0 flex-wrap items-center gap-2">
              <span data-testid="refund-due">{{ formatDateTime(order.refund.dueAt) }}</span>
              <Badge
                v-if="order.refund.overdue"
                data-testid="refund-overdue"
                variant="danger"
              >
                Po terminie
              </Badge>
            </dd>
            <dt class="text-muted-foreground">
              Stan
            </dt>
            <dd
              data-testid="refund-state"
              class="min-w-0"
            >
              {{ order.refund.completedAt ? "Wykonany" : "Do wykonania" }}
            </dd>
            <template v-if="order.refund.completedAt">
              <dt class="text-muted-foreground">
                Wykonany
              </dt>
              <dd
                data-testid="refund-completed"
                class="min-w-0 break-words"
              >
                {{ formatDateTime(order.refund.completedAt) }}<span v-if="order.refund.completedByUsername">, {{ order.refund.completedByUsername }}</span>
              </dd>
              <template v-if="order.refund.note">
                <dt class="text-muted-foreground">
                  Notatka
                </dt>
                <dd
                  data-testid="refund-note"
                  class="min-w-0 break-words whitespace-pre-line"
                >
                  {{ order.refund.note }}
                </dd>
              </template>
            </template>
            <template v-if="order.paymentId">
              <dt class="text-muted-foreground">
                Płatność do zwrotu
              </dt>
              <dd
                data-testid="refund-payment-id"
                class="min-w-0 font-mono text-xs break-all"
              >
                {{ order.paymentId }}
              </dd>
            </template>
          </dl>
        </FormSection>

        <FormSection
          v-if="order.returns.length > 0"
          title="Zwroty"
          data-testid="order-returns"
        >
          <OrderReturns
            :returns="order.returns"
            :lines="order.lines"
            :payment-id="order.paymentId"
            :documents="documents"
            :refundable="refundableReturns"
            :restockable="restockableReturns"
            @refund="(item, trigger) => open({ kind: 'refund', returnId: item.returnId, sequence: item.sequence }, trigger)"
            @restock="(item, trigger) => open({ kind: 'restock', returnId: item.returnId, sequence: item.sequence }, trigger)"
          />
        </FormSection>

        <FormSection
          v-if="order.returnRequests.length > 0"
          title="Zgłoszenia"
          data-testid="order-return-requests"
        >
          <OrderReturnRequests :requests="order.returnRequests" />
        </FormSection>

        <FormSection
          title="Płatności"
          data-testid="payments"
        >
          <Skeleton
            v-if="payments === null && paymentsLoading"
            data-testid="payments-loading"
            class="h-16 w-full"
          />
          <Alert
            v-else-if="paymentsError"
            data-testid="payments-error"
            variant="destructive"
          >
            <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
              <span>{{ paymentsError }}</span>
              <Button
                v-if="!paymentsForbidden"
                type="button"
                variant="outline"
                size="sm"
                data-testid="payments-retry"
                @click="retryPayments()"
              >
                Spróbuj ponownie
              </Button>
            </AlertDescription>
          </Alert>
          <p
            v-else-if="payments !== null && payments.length === 0"
            data-testid="payments-empty"
            class="text-sm text-muted-foreground"
          >
            Zamówienie nie ma płatności.
          </p>
          <ul
            v-else-if="payments !== null"
            class="flex flex-col divide-y divide-separator"
          >
            <li
              v-for="item in payments"
              :key="item.paymentId"
              data-testid="payment-row"
              class="flex flex-col gap-2 py-3 first:pt-0 last:pb-0"
            >
              <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span
                  data-testid="payment-provider"
                  class="font-semibold"
                >{{ providerLabel(item.provider) }}</span>
                <Badge
                  data-testid="payment-status"
                  :variant="paymentStatusLabel(item.status).variant"
                >
                  {{ paymentStatusLabel(item.status).label }}
                </Badge>
                <span
                  data-testid="payment-amount"
                  class="ml-auto font-semibold tabular-nums"
                >{{ formatMoney(item.amount, item.currency) }}</span>
              </div>
              <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm">
                <dt class="text-muted-foreground">
                  Rozpoczęta
                </dt>
                <dd
                  data-testid="payment-created"
                  class="min-w-0"
                >
                  {{ formatDateTime(item.createdAt) }}
                </dd>
                <template v-if="item.executedAt">
                  <dt class="text-muted-foreground">
                    Zapłacona
                  </dt>
                  <dd
                    data-testid="payment-executed"
                    class="min-w-0"
                  >
                    {{ formatDateTime(item.executedAt) }}
                  </dd>
                </template>
                <dt class="text-muted-foreground">
                  Identyfikator
                </dt>
                <dd
                  data-testid="payment-row-id"
                  class="min-w-0 font-mono text-xs break-all"
                >
                  {{ item.paymentId }}
                </dd>
              </dl>
              <div
                v-if="item.refund"
                data-testid="payment-refund"
                class="flex flex-col gap-1 text-sm"
              >
                <span
                  data-testid="payment-refund-state"
                  class="font-semibold"
                >{{ item.refund.completion ? "Zwrócona" : "Do zwrotu" }}: {{ refundReasonLabel(item.refund.reason) }}</span>
                <template v-if="item.refund.completion">
                  <span
                    data-testid="payment-refund-completed"
                    class="break-words"
                  >{{ formatDateTime(item.refund.completion.completedAt) }}, {{ item.refund.completion.staffUsername }}</span>
                  <span
                    v-if="item.refund.completion.note"
                    data-testid="payment-refund-note"
                    class="break-words"
                  >{{ item.refund.completion.note }}</span>
                </template>
                <template v-else>
                  <span data-testid="payment-refund-since">Od {{ formatDateTime(item.refund.requiredAt) }}</span>
                  <RouterLink
                    v-if="showPaymentRefundsLink"
                    data-testid="payment-refund-link"
                    class="w-fit rounded-sm text-interface underline underline-offset-4"
                    :to="{ name: 'payment-refunds' }"
                  >
                    Przejdź do zwrotów płatności
                  </RouterLink>
                </template>
              </div>
            </li>
          </ul>
        </FormSection>
      </div>

      <div
        data-testid="order-side"
        class="flex min-w-0 flex-col gap-3"
      >
        <FormSection title="Klient">
          <dl
            data-testid="contact"
            class="flex flex-col gap-3 text-sm"
          >
            <div class="flex flex-col gap-0.5">
              <dt class="text-muted-foreground">
                Imię i nazwisko
              </dt>
              <dd class="min-w-0 wrap-anywhere">
                {{ nameOrRemoved(order.fullName) }}
              </dd>
            </div>
            <div class="flex flex-col gap-0.5">
              <dt class="text-muted-foreground">
                E-mail
              </dt>
              <dd class="min-w-0">
                <a
                  v-if="order.email"
                  :href="`mailto:${order.email}`"
                  :title="order.email"
                  class="rounded-sm break-words text-interface underline underline-offset-4"
                ><!-- The address may wrap after „@”, not in the middle of the domain. -->{{ emailParts(order.email)[0] }}<wbr>{{ emailParts(order.email)[1] }}</a>
                <template v-else>
                  {{ valueOrDash(order.email) }}
                </template>
              </dd>
            </div>
            <div class="flex flex-col gap-0.5">
              <dt class="text-muted-foreground">
                Telefon
              </dt>
              <dd class="min-w-0 wrap-anywhere">
                {{ valueOrDash(order.phone) }}
              </dd>
            </div>
          </dl>
          <div class="flex flex-wrap gap-x-4 gap-y-1.5">
            <RouterLink
              v-if="showCustomerCard && order.customerId"
              data-testid="customer-card"
              class="w-fit rounded-sm text-sm text-interface underline underline-offset-4"
              :to="{ name: 'customer', params: { customerId: order.customerId } }"
            >
              Karta klienta
            </RouterLink>
            <RouterLink
              v-if="order.email"
              data-testid="other-orders"
              class="w-fit rounded-sm text-sm text-interface underline underline-offset-4"
              :to="{ name: 'orders', query: { q: order.email } }"
            >
              Inne zamówienia klienta
            </RouterLink>
          </div>
        </FormSection>

        <FormSection
          v-if="order.pickupPoint"
          title="Punkt odbioru"
        >
          <address
            data-testid="pickup-point"
            class="min-w-0 text-sm not-italic wrap-anywhere"
          >
            <span class="font-semibold">{{ order.pickupPoint.name }} ({{ order.pickupPoint.code }})</span><br>
            {{ order.pickupPoint.street }}<br>
            {{ order.pickupPoint.postalCode }} {{ order.pickupPoint.city }}<br>
            <span class="text-muted-foreground">{{ order.pickupPoint.openingHours }}</span>
          </address>
        </FormSection>
        <FormSection
          v-else
          title="Adres dostawy"
        >
          <address
            data-testid="address"
            class="min-w-0 text-sm not-italic wrap-anywhere"
          >
            <template v-if="order.shippingAddress?.street">
              {{ order.shippingAddress.street }}<br>
              {{ order.shippingAddress.postalCode }} {{ order.shippingAddress.city }}<br>
            </template>
            <template v-else>
              {{ REMOVED_NAME }}<br>
            </template>
            {{ order.shippingAddress?.country ?? "PL" }}
          </address>
        </FormSection>

        <FormSection title="Dane do faktury">
          <div data-testid="billing">
            <dl
              v-if="order.billingDetails"
              class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
            >
              <dt class="text-muted-foreground">
                {{ order.billingDetails.type === "company" ? "Firma" : "Osoba prywatna" }}
              </dt>
              <dd class="break-words">
                {{ order.billingDetails.name }}
              </dd>
              <template v-if="order.billingDetails.nip">
                <dt class="text-muted-foreground">
                  NIP
                </dt>
                <dd class="font-mono">
                  {{ order.billingDetails.nip }}
                </dd>
              </template>
              <dt class="text-muted-foreground">
                Adres
              </dt>
              <dd>
                <address class="min-w-0 not-italic wrap-anywhere">
                  {{ order.billingDetails.street }}<br>
                  {{ order.billingDetails.postalCode }} {{ order.billingDetails.city }}<br>
                  {{ order.billingDetails.country }}
                </address>
              </dd>
            </dl>
            <p
              v-else
              class="text-sm text-muted-foreground"
            >
              Dane kupującego z kontaktu i adresu dostawy.
            </p>
          </div>
        </FormSection>

        <FormSection
          v-if="order.shipment"
          title="Przesyłka"
          data-testid="shipment"
        >
          <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm">
            <dt class="text-muted-foreground">
              Numer przesyłki
            </dt>
            <dd
              data-testid="tracking-number"
              class="min-w-0 font-mono text-xs break-all"
            >
              {{ order.shipment.trackingNumber }}
            </dd>
          </dl>
          <a
            v-if="order.shipment.trackingUrl"
            data-testid="tracking-link"
            :href="order.shipment.trackingUrl"
            target="_blank"
            rel="noopener noreferrer"
            class="w-fit rounded-sm text-sm text-interface underline underline-offset-4"
          >
            Śledź przesyłkę<span class="sr-only"> (otwiera się w nowej karcie)</span>
          </a>
        </FormSection>

        <FormSection title="Płatność">
          <dl
            data-testid="dates"
            class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
          >
            <dt class="text-muted-foreground">
              Złożone
            </dt>
            <dd class="min-w-0">
              {{ formatDateTime(order.placedAt) }}
            </dd>
            <template v-if="order.status === 'new'">
              <dt class="text-muted-foreground">
                Termin płatności
              </dt>
              <dd
                data-testid="payment-deadline"
                class="min-w-0"
              >
                {{ formatDateTime(order.paymentDeadline) }}
              </dd>
            </template>
            <template v-if="order.paidAt">
              <dt class="text-muted-foreground">
                Opłacone
              </dt>
              <dd class="min-w-0">
                {{ formatDateTime(order.paidAt) }}
              </dd>
            </template>
            <template v-if="order.shippedAt">
              <dt class="text-muted-foreground">
                Wysłane
              </dt>
              <dd class="min-w-0">
                {{ formatDateTime(order.shippedAt) }}
              </dd>
            </template>
            <template v-if="order.deliveredAt">
              <dt class="text-muted-foreground">
                Dostarczone
              </dt>
              <dd class="min-w-0">
                {{ formatDateTime(order.deliveredAt) }}
              </dd>
            </template>
            <template v-if="order.cancelledAt">
              <dt class="text-muted-foreground">
                Anulowane
              </dt>
              <dd
                data-testid="cancelled-at"
                class="min-w-0 break-words"
              >
                {{ formatDateTime(order.cancelledAt) }}{{ cancellationReasonLabel(order.cancellationReason) ? ` (${cancellationReasonLabel(order.cancellationReason)})` : "" }}
              </dd>
            </template>
            <template v-if="order.returnedAt">
              <dt class="text-muted-foreground">
                Zwrócone
              </dt>
              <dd class="min-w-0">
                {{ formatDateTime(order.returnedAt) }}
              </dd>
            </template>
          </dl>
          <div
            v-if="order.paymentId"
            class="flex flex-col gap-1.5 text-sm"
          >
            <span class="text-muted-foreground">Identyfikator płatności</span>
            <code
              ref="paymentIdElement"
              data-testid="payment-id"
              class="font-mono text-xs break-all"
            >{{ order.paymentId }}</code>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
              <Button
                type="button"
                variant="outline"
                size="sm"
                data-testid="copy-payment-id"
                aria-label="Kopiuj identyfikator płatności"
                @click="copyPaymentId"
              >
                <Copy aria-hidden="true" />
                Kopiuj
              </Button>
              <p
                role="status"
                data-testid="copy-status"
                class="text-xs text-muted-foreground empty:hidden"
              >
                {{ copyStatus }}
              </p>
            </div>
          </div>
        </FormSection>
        <OrderInvoices
          v-if="showInvoices"
          :order-id="order.orderId"
          :version="order.version"
          @documents="(read) => (documents = read)"
        />
      </div>
    </div>

    <Dialog
      :open="dialogOpen"
      @update:open="onOpenChange"
    >
      <DialogContent
        data-testid="change-dialog"
        :class="`${DIALOG_CLASS} w-[min(28rem,calc(100vw-2rem))]`"
        @open-auto-focus="focusNote"
        @close-auto-focus="onCloseAutoFocus"
      >
        <DialogHeader>
          <DialogTitle>{{ dialogTitle.before }}<span class="whitespace-nowrap">{{ order?.number }}</span>{{ dialogTitle.after }}</DialogTitle>
          <DialogDescription class="sr-only">
            Zamówienie {{ order?.number }}
          </DialogDescription>
        </DialogHeader>
        <Alert
          v-if="dialogMessage"
          ref="changeAlert"
          data-testid="change-error"
          variant="destructive"
          tabindex="-1"
        >
          <AlertDescription>{{ dialogMessage }}</AlertDescription>
        </Alert>
        <Alert
          v-if="cancelPaymentWarning"
          data-testid="cancel-payment-warning"
          variant="warning"
        >
          <AlertDescription>{{ CANCEL_PAYMENT_WARNING }}</AlertDescription>
        </Alert>
        <section
          v-if="effects"
          data-testid="transition-effects"
          aria-labelledby="transition-effects-title"
          class="flex flex-col gap-1.5 rounded-md bg-muted px-3 py-2.5 text-sm"
        >
          <h3
            id="transition-effects-title"
            class="font-semibold text-heading"
          >
            Skutki
          </h3>
          <ul class="flex list-disc flex-col gap-1 ps-5">
            <li
              v-if="effects.refund"
              data-testid="effect-refund"
            >
              Zwrot pieniędzy: <span class="font-semibold tabular-nums">{{ formatMoney(effects.refund.amount, effects.refund.currency) }}</span>, termin do {{ formatDateTime(effects.refund.dueAt) }}
            </li>
            <li data-testid="effect-email">
              {{ effects.customerNotified ? "Klient dostanie e-mail" : "Klient nie dostanie e-maila" }}
            </li>
            <li
              v-if="effects.stockReleased"
              data-testid="effect-stock"
            >
              Rezerwacja wróci na stan
            </li>
            <li
              v-if="effects.invoiceIssued"
              data-testid="effect-invoice"
            >
              Zostanie wystawiona faktura
            </li>
            <li
              v-if="effects.invoiceCorrected"
              data-testid="effect-invoice-correction"
            >
              Zostanie wystawiona korekta faktury
            </li>
          </ul>
        </section>
        <fieldset
          v-if="askingPieces"
          class="flex min-w-0 flex-col gap-3"
        >
          <legend class="mb-1 text-sm">
            {{
              restocking
                ? "Wpisz, ile sztuk każdej pozycji nadaje się do sprzedaży: te sztuki wrócą na stan."
                : "Wpisz, ile sztuk każdej pozycji wróciło."
            }}
          </legend>
          <div
            v-if="restocking"
            class="flex flex-col gap-1.5"
          >
            <WarehouseCombobox
              id="restock-warehouse"
              v-model="restockWarehouseId"
              data-testid="restock-warehouse"
              :warehouses="warehouses.items.value"
              :disabled="statusSending || warehouses.loading.value"
              :invalid="restockWarehouseError !== null"
              :described-by="restockWarehouseError !== null ? 'restock-warehouse-error' : undefined"
            />
            <p
              v-if="warehouses.error.value"
              data-testid="restock-warehouses-error"
              class="flex flex-wrap items-center gap-2 text-sm text-status-danger"
            >
              {{ warehouses.error.value }}
              <Button
                id="restock-warehouses-retry"
                type="button"
                variant="outline"
                size="sm"
                @click="retryRestockWarehouses()"
              >
                Spróbuj ponownie
              </Button>
            </p>
            <p
              v-if="restockWarehouseError"
              id="restock-warehouse-error"
              data-testid="restock-warehouse-error"
              data-form-error
              class="text-sm text-status-danger"
            >
              {{ restockWarehouseError }}
            </p>
          </div>
          <div
            v-for="(line, index) in pieceLines"
            :key="line.variantId"
            class="flex flex-col gap-1.5"
          >
            <Label
              :for="`${pieceIdPrefix}-quantity-${index}`"
              :data-testid="`${pieceIdPrefix}-label`"
              class="break-words"
            >
              {{ line.name }}
            </Label>
            <Input
              :id="`${pieceIdPrefix}-quantity-${index}`"
              v-model="pieces[index]"
              :data-testid="`${pieceIdPrefix}-quantity`"
              type="number"
              inputmode="numeric"
              min="0"
              :max="line.most"
              step="1"
              class="w-28"
              :readonly="statusSending"
              autocomplete="off"
              :aria-invalid="pieceErrors[index] ? 'true' : undefined"
              :aria-describedby="
                pieceErrors[index] ? `${pieceIdPrefix}-quantity-${index}-hint ${pieceIdPrefix}-quantity-${index}-error` : `${pieceIdPrefix}-quantity-${index}-hint`
              "
              @input="onPiecesInput()"
              @keydown.enter.prevent="submit()"
            />
            <p
              :id="`${pieceIdPrefix}-quantity-${index}-hint`"
              :data-testid="`${pieceIdPrefix}-hint`"
              class="text-sm text-muted-foreground"
            >
              {{ line.hint }}
            </p>
            <p
              v-if="pieceErrors[index]"
              :id="`${pieceIdPrefix}-quantity-${index}-error`"
              data-form-error
              class="text-sm text-status-danger"
            >
              {{ pieceErrors[index] }}
            </p>
          </div>
        </fieldset>
        <div
          v-if="returning"
          class="flex flex-col gap-1"
        >
          <p
            data-testid="return-quote"
            class="text-sm"
            aria-live="polite"
            aria-atomic="true"
          >
            <template v-if="quote.state === 'quoted'">
              Kwota zwrotu: <span class="font-semibold">{{ formatMoney(quote.amount, quote.currency) }}</span>
              <span
                data-testid="return-quote-due"
                class="block"
              >Termin zwrotu: {{ formatDateTime(quote.dueAt) }}</span>
            </template>
            <template v-else-if="quote.state === 'error'">
              <span class="text-status-danger">{{ quote.message }}</span>
            </template>
            <template v-else>
              Liczymy kwotę zwrotu…
            </template>
          </p>
          <p
            v-if="order?.delivery && order.delivery.gross > 0"
            data-testid="return-delivery-note"
            class="text-sm text-muted-foreground"
          >
            {{ DELIVERY_NOTE }}
          </p>
        </div>
        <div class="flex flex-col gap-1.5">
          <Label for="change-note">
            {{ required ? "Notatka (wymagana)" : "Notatka (opcjonalnie)" }}
          </Label>
          <Input
            id="change-note"
            ref="noteInput"
            v-model="note"
            data-testid="change-note"
            :maxlength="utf16MaxLength(500)"
            :readonly="statusSending"
            autocomplete="off"
            :aria-invalid="noteError !== null ? 'true' : undefined"
            :aria-describedby="noteError !== null ? 'change-note-error' : undefined"
            @keydown.enter.prevent="submit()"
          />
          <p
            v-if="noteError"
            id="change-note-error"
            data-testid="change-note-error"
            data-form-error
            class="text-sm text-status-danger"
          >
            {{ noteError }}
          </p>
        </div>
        <div
          v-if="shipping"
          class="flex flex-col gap-1.5"
        >
          <Label for="change-tracking-number-field">
            Numer przesyłki (opcjonalnie)
          </Label>
          <Input
            id="change-tracking-number-field"
            ref="trackingNumberInput"
            v-model="trackingNumber"
            data-testid="change-tracking-number-field"
            :readonly="statusSending"
            :maxlength="TRACKING_MAX_LENGTH"
            autocomplete="off"
            :aria-invalid="trackingNumberError !== null ? 'true' : undefined"
            :aria-describedby="trackingNumberError !== null ? 'change-tracking-number-hint change-tracking-number-field-error' : 'change-tracking-number-hint'"
            @keydown.enter.prevent="submit()"
          />
          <p
            id="change-tracking-number-hint"
            class="text-sm text-muted-foreground"
          >
            {{ TRACKING_HINT }}
          </p>
          <p
            v-if="trackingNumberError"
            id="change-tracking-number-field-error"
            data-testid="change-tracking-number-field-error"
            data-form-error
            class="text-sm text-status-danger"
          >
            {{ trackingNumberError }}
          </p>
        </div>
        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            data-testid="change-cancel"
            @click="dismissDialog()"
          >
            Wróć
          </Button>
          <Button
            type="button"
            :variant="destructive ? 'destructive' : 'interface'"
            data-testid="change-submit"
            :aria-disabled="saving ? 'true' : undefined"
            @click="submit()"
          >
            {{ submitLabel }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Dialog
      :open="trackingOpen"
      @update:open="onTrackingOpenChange"
    >
      <DialogContent
        data-testid="tracking-dialog"
        :class="`${DIALOG_CLASS} w-[min(28rem,calc(100vw-2rem))]`"
        @open-auto-focus="focusTrackingNumber"
        @close-auto-focus="onTrackingCloseAutoFocus"
      >
        <DialogHeader>
          <DialogTitle>{{ trackingTitle.before }}<span class="whitespace-nowrap">{{ order?.number }}</span>{{ trackingTitle.after }}</DialogTitle>
          <DialogDescription class="sr-only">
            Zamówienie {{ order?.number }}
          </DialogDescription>
        </DialogHeader>
        <Alert
          v-if="trackingMessage"
          ref="trackingAlert"
          data-testid="tracking-error"
          variant="destructive"
          tabindex="-1"
        >
          <AlertDescription>{{ trackingMessage }}</AlertDescription>
        </Alert>
        <div class="flex flex-col gap-1.5">
          <Label for="tracking-number">
            Numer przesyłki
          </Label>
          <Input
            id="tracking-number"
            ref="trackingInput"
            v-model="trackingValue"
            data-testid="tracking-number-input"
            :readonly="trackingSending"
            :maxlength="TRACKING_MAX_LENGTH"
            autocomplete="off"
            :aria-invalid="trackingError !== null ? 'true' : undefined"
            :aria-describedby="trackingError !== null ? 'tracking-number-hint tracking-number-error' : 'tracking-number-hint'"
            @keydown.enter.prevent="submitTracking()"
          />
          <p
            id="tracking-number-hint"
            class="text-sm text-muted-foreground"
          >
            {{ TRACKING_HINT }}. Puste pole usuwa numer.
          </p>
          <p
            v-if="trackingError"
            id="tracking-number-error"
            data-testid="tracking-number-error"
            data-form-error
            class="text-sm text-status-danger"
          >
            {{ trackingError }}
          </p>
        </div>
        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            data-testid="tracking-cancel"
            @click="dismissTracking()"
          >
            Wróć
          </Button>
          <Button
            type="button"
            variant="interface"
            data-testid="tracking-submit"
            :aria-disabled="saving ? 'true' : undefined"
            @click="submitTracking()"
          >
            Zapisz numer
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="header?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
