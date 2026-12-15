<script setup lang="ts">
import { ImageIcon } from "lucide-vue-next";
import { computed, nextTick, ref, watch } from "vue";
import { RouterLink, useRoute } from "vue-router";
import { toast } from "vue-sonner";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Skeleton } from "@/components/ui/skeleton";
import { TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { canManageInvoices, canViewCustomers } from "@/auth/permissions";
import { useOrderInvoices } from "@/invoices/useOrderInvoices";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { focusAfterAction } from "@/lib/focus";
import { utf16MaxLength } from "@/lib/textLimit";
import { statusLabel } from "@/orders/format";
import { formatDateTime, formatMoney } from "@/prices/format";
import { thumbnailSources } from "@/products/thumbnail";
import { formatDay } from "@/reports/format";
import { kindLabel, reasonLabel, requestStatusLabel } from "@/return-requests/format";
import { requestHistory } from "@/return-requests/requestHistory";
import { useAuthStore } from "@/stores/auth";
import { type AcceptedPieces, type DecisionResult, NOT_FOUND_MESSAGE, useReturnRequestDetail } from "@/return-requests/useReturnRequestDetail";

/**
 * The card of a return or complaint request (docs/features/post-sale/spec.md, „Panel”): what the customer asked for, the
 * lines with the pieces ordered, returned so far and requested, the refund of the requested pieces and the decision.
 * „Przyjmij” registers a return of the order with the pieces accepted (the API's return of the panel), „Odrzuć” sends the
 * reason to the customer; both only when the API allows it (`canDecide`). The layout is the ticket of Paces
 * (apps-ticket-details): the customer, the request, its lines and its history on the left; the decision with the term
 * of the answer to a complaint, the return the acceptance registered and the order on the right. The customer, the
 * images and codes of the lines, the return and the correction come from the order card and its documents as the API
 * gives them (read once the request is shown, and again when it changes); the panel computes nothing.
 */
const route = useRoute();
const requestId = () => String(route.params.requestId);
const detail = useReturnRequestDetail(requestId);
const { request, loading, error, forbidden, notFound, busy } = detail;
const auth = useAuthStore();

// The order of the request: its customer, lines, returns and documents, read again with each version of the request
// (an acceptance registers a return). Another order is never shown for the request: the one of the previous request
// goes at once, and a failure says what it leaves out.
const orderId = () => request.value?.orderId ?? "";
const order = ref<components["schemas"]["BackofficeOrder"] | null>(null);
const orderFailed = ref(false);
let orderRead = 0;
watch(
  () => (request.value ? `${request.value.orderId}:${request.value.version}` : null),
  async (key) => {
    const read = ++orderRead;
    orderFailed.value = false;
    if (key === null || order.value?.orderId !== orderId()) {
      order.value = null;
    }
    if (key === null) {
      return;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/orders/{orderId}", { params: { path: { orderId: orderId() } } });
      if (read === orderRead) {
        order.value = result.data ?? null;
        orderFailed.value = result.data === undefined;
      }
    } catch {
      if (read === orderRead) {
        order.value = null;
        orderFailed.value = true;
      }
    }
  },
  { immediate: true },
);
const documents = useOrderInvoices(orderId, () => (canManageInvoices(auth.staff) && order.value !== null ? order.value.version : null));

const orderReturn = computed(() => (request.value?.returnId ? (order.value?.returns.find((candidate) => candidate.returnId === request.value!.returnId) ?? null) : null));
const correction = computed(() => (orderReturn.value ? (documents.invoices.value?.find((document) => document.returnSequence === orderReturn.value!.sequence) ?? null) : null));
const history = computed(() => (request.value ? requestHistory(request.value, orderReturn.value, correction.value) : []));
const orderLine = (variantId: string) => order.value?.lines.find((line) => line.variantId === variantId) ?? null;

const HEAD = "px-2 text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase";
const DIALOG_CLASS = "max-h-[calc(100dvh-2rem)] max-w-none overflow-y-auto sm:max-w-none w-[min(32rem,calc(100vw-2rem))]";
const TEXT_MAX_LENGTH = 500;
const QUOTE_DELAY_MS = 300;

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const decisionCard = ref<InstanceType<typeof FormSection> | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);

const title = computed(() => {
  if (request.value) {
    return `Zgłoszenie ${request.value.number}`;
  }
  if (notFound.value) {
    return "Nie znaleziono zgłoszenia";
  }
  return error.value ? "Nie udało się wczytać zgłoszenia" : "Zgłoszenie";
});

const crumbs = computed(() => [
  { label: "Zamówienia", to: { name: "orders" } },
  { label: "Zgłoszenia", to: { name: "return-requests" } },
  { label: request.value?.number ?? "Zgłoszenie" },
]);

const showSkeleton = computed(() => request.value === null && loading.value && error.value === null && !notFound.value);
const status = computed(() => (request.value ? requestStatusLabel(request.value.status) : null));

function lineName(line: { productName: string; variantLabel: string }): string {
  return line.variantLabel ? `${line.productName} (${line.variantLabel})` : line.productName;
}

function elementOf(target: { $el: unknown } | null): HTMLElement | null {
  return (target?.$el as HTMLElement | undefined) ?? null;
}

async function retryLoad(): Promise<void> {
  const trigger = elementOf(retryButton.value);
  await detail.retry();
  await nextTick();
  focusAfterAction(trigger, header.value?.heading ?? null);
}

// After a conflict the card is read again and the page, not the window, says what happened.
const conflict = ref<string | null>(null);
const conflictAlert = ref<InstanceType<typeof Alert> | null>(null);

// ---- The windows of the decision ------------------------------------------------------------------------------------

type Decision = "accept" | "reject";

const open = ref<Decision | null>(null);
// The window shown; it stays after the window closes, so that its text does not change while it fades.
const shown = ref<Decision>("accept");
const note = ref("");
const reason = ref("");
const pieces = ref<string[]>([]);
const fieldErrors = ref<Record<string, string>>({});
const dialogMessage = ref<string | null>(null);
const sending = ref(false);
// Counts the openings and closings: an answer reaches only the window it was sent from.
let session = 0;
let opener: HTMLElement | null = null;
let afterClose: "done" | "conflict" | null = null;

const dialogAlert = ref<InstanceType<typeof Alert> | null>(null);
const textInput = ref<InstanceType<typeof Input> | null>(null);

type Quote = { state: "quoted"; amount: number; currency: string } | { state: "loading" } | { state: "error"; message: string };
const quote = ref<Quote>({ state: "loading" });
let quoteTimer: ReturnType<typeof setTimeout> | undefined;
let quoteRequest = 0;

const lines = computed(() => request.value?.lines ?? []);

function openDecision(decision: Decision, event: MouseEvent): void {
  const current = request.value;
  if (current === null || busy.value) {
    return;
  }
  session++;
  opener = event.currentTarget as HTMLElement;
  afterClose = null;
  shown.value = decision;
  note.value = "";
  reason.value = "";
  fieldErrors.value = {};
  dialogMessage.value = null;
  // The acceptance starts from every piece requested, whose refund the API gave with the request.
  pieces.value = current.lines.map((line) => String(line.requestedQuantity));
  clearTimeout(quoteTimer);
  quoteRequest++;
  quote.value = current.quoteAmount === null ? { state: "error", message: "Zgłoszonych sztuk nie da się już zwrócić w całości. Zmień liczby sztuk." } : { state: "quoted", amount: current.quoteAmount, currency: current.currency };
  open.value = decision;
}

function closeDialog(): void {
  session++;
  sending.value = false;
  clearTimeout(quoteTimer);
  quoteRequest++;
  open.value = null;
}

function dismissDialog(): void {
  if (!sending.value) {
    closeDialog();
  }
}

function onOpenChange(value: boolean): void {
  if (!value) {
    dismissDialog();
  }
}

function pieceField(index: number): HTMLElement | null {
  return document.getElementById(`accept-quantity-${index}`);
}

// The window opens on its first field: the pieces of the first line for the acceptance, the reason for the rejection.
function focusFirst(event: Event): void {
  event.preventDefault();
  (shown.value === "accept" ? pieceField(0) : elementOf(textInput.value))?.focus();
}

// After the conflict to its message; otherwise back to the button that opened the window, and to the heading of the
// card of the decision when the button is gone (the decided request has none), never to the body.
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
      focusAfterAction(trigger, decisionCard.value?.heading ?? header.value?.heading ?? null);
    }
  });
}

/** The pieces typed, in the order of the lines; null while one is not a whole number from 0. */
function acceptedPieces(): AcceptedPieces[] | null {
  const sent: AcceptedPieces[] = [];
  let valid = true;
  const errors: Record<string, string> = {};
  lines.value.forEach((line, index) => {
    const text = (pieces.value[index] ?? "").trim();
    if (!/^\d{1,4}$/.test(text)) {
      errors[`lines[${index}].quantity`] = "Podaj liczbę sztuk od 0.";
      valid = false;
      return;
    }
    sent.push({ variantId: line.variantId, quantity: Number(text) });
  });
  fieldErrors.value = errors;
  return valid ? sent : null;
}

// The staff member changed the pieces: the refund is asked again once they stop typing.
function onPiecesInput(): void {
  clearTimeout(quoteTimer);
  quoteRequest++;
  quote.value = { state: "loading" };
  quoteTimer = setTimeout(() => void askQuote(), QUOTE_DELAY_MS);
}

async function askQuote(): Promise<void> {
  quoteTimer = undefined;
  const sent = ++quoteRequest;
  const accepted = acceptedPieces();
  if (accepted === null) {
    quote.value = { state: "error", message: "Popraw liczby sztuk, a policzymy kwotę zwrotu." };
    return;
  }
  // The return quote takes only the lines with pieces; the indexes of its errors are of those lines.
  const withPieces = accepted.filter((line) => line.quantity > 0);
  if (withPieces.length === 0) {
    quote.value = { state: "error", message: "Przyjmij co najmniej jedną sztukę." };
    return;
  }
  const answer = await detail.quote(withPieces);
  if (sent !== quoteRequest) {
    return;
  }
  switch (answer.status) {
    case "quoted":
      quote.value = { state: "quoted", amount: answer.amount, currency: answer.currency };
      break;
    case "invalid": {
      const messages = Object.values(answer.fields);
      quote.value = { state: "error", message: [...messages, answer.message].filter((text) => text !== null).join(" ") || "Popraw liczby sztuk, a policzymy kwotę zwrotu." };
      break;
    }
    case "failed":
      quote.value = { state: "error", message: answer.message };
      break;
  }
}

async function focusProblem(): Promise<void> {
  await nextTick();
  const firstField = Object.keys(fieldErrors.value)[0];
  const index = firstField === undefined ? undefined : /^lines\[(\d+)\]/.exec(firstField)?.[1];
  if (index !== undefined) {
    pieceField(Number(index))?.focus();
  } else if (firstField === "note" || firstField === "reason") {
    elementOf(textInput.value)?.focus();
  } else {
    elementOf(dialogAlert.value)?.focus();
  }
}

async function submit(): Promise<void> {
  const decision = open.value;
  if (decision === null || sending.value || busy.value) {
    return;
  }
  dialogMessage.value = null;
  fieldErrors.value = {};
  let send: () => Promise<DecisionResult>;
  if (decision === "accept") {
    const accepted = acceptedPieces();
    if (note.value.trim() === "") {
      fieldErrors.value = { ...fieldErrors.value, note: "Podaj notatkę zwrotu." };
    }
    if (accepted === null || fieldErrors.value.note !== undefined) {
      void focusProblem();
      return;
    }
    send = () => detail.accept(accepted, note.value);
  } else {
    if (reason.value.trim() === "") {
      fieldErrors.value = { reason: "Podaj powód odrzucenia. Klient dostanie go e-mailem." };
      void focusProblem();
      return;
    }
    send = () => detail.reject(reason.value);
  }
  const sentFrom = session;
  sending.value = true;
  const result = await send();
  if (sentFrom !== session) {
    return;
  }
  sending.value = false;
  switch (result.status) {
    case "saved":
      conflict.value = null;
      afterClose = "done";
      toast.success(decision === "accept" ? "Zgłoszenie przyjęte. Zwrot jest w zamówieniu." : "Zgłoszenie odrzucone. Klient dostanie e-mail z powodem.");
      closeDialog();
      break;
    case "conflict":
      conflict.value = result.message;
      afterClose = "conflict";
      closeDialog();
      break;
    case "invalid":
      fieldErrors.value = result.fields;
      dialogMessage.value = result.message;
      void focusProblem();
      break;
    case "failed":
    case "unknown":
      dialogMessage.value = result.message;
      void focusProblem();
      break;
    case "ignored":
      closeDialog();
      break;
  }
}

const dialogOpen = computed(() => open.value !== null);
const textField = computed(() => (shown.value === "accept" ? "note" : "reason"));
const textError = computed(() => fieldErrors.value[textField.value] ?? null);
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      :title="title"
      :crumbs="crumbs"
    >
      <template
        v-if="status"
        #status
      >
        <Badge
          data-testid="request-status"
          :variant="status.variant"
        >
          {{ status.label }}
        </Badge>
      </template>
    </PageHeader>

    <Alert
      v-if="conflict"
      ref="conflictAlert"
      data-testid="request-conflict"
      tabindex="-1"
    >
      <AlertDescription>{{ conflict }}</AlertDescription>
    </Alert>

    <Alert
      v-if="notFound"
      data-testid="not-found"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ NOT_FOUND_MESSAGE }}</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink
            data-testid="to-list"
            :to="{ name: 'return-requests' }"
          >
            Wróć do listy zgłoszeń
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>

    <Alert
      v-if="error"
      data-testid="request-error"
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

    <Skeleton
      v-if="showSkeleton"
      data-testid="request-loading"
      class="h-80 w-full"
    />

    <!-- From 1280 px two columns: the request on the left, the side column of 320 px on the right. Below that one column
         with the side one above, which is the order of the source (and of Tab), as in the order details. -->
    <div
      v-if="request"
      class="grid gap-3 xl:grid-cols-[minmax(0,1fr)_20rem] xl:items-start"
    >
      <div class="flex min-w-0 flex-col gap-3 xl:col-start-2 xl:row-start-1">
        <FormSection
          ref="decisionCard"
          title="Decyzja"
        >
          <p
            v-if="request.answerDueOn && request.status === 'submitted'"
            data-testid="request-answer-due"
            class="mb-3 flex flex-wrap items-center gap-2 text-sm"
          >
            <span><span class="text-muted-foreground">Termin odpowiedzi:</span> {{ formatDay(request.answerDueOn) }}</span>
            <Badge
              v-if="request.answerOverdue"
              data-testid="request-answer-overdue"
              variant="danger"
            >
              Po terminie
            </Badge>
          </p>
          <div
            v-if="request.canDecide"
            class="grid grid-cols-2 gap-2"
          >
            <Button
              type="button"
              variant="interface"
              data-testid="accept-request"
              :aria-disabled="busy ? 'true' : undefined"
              @click="openDecision('accept', $event)"
            >
              Przyjmij
            </Button>
            <Button
              type="button"
              variant="destructive"
              data-testid="reject-request"
              :aria-disabled="busy ? 'true' : undefined"
              @click="openDecision('reject', $event)"
            >
              Odrzuć
            </Button>
          </div>
          <dl
            v-else
            data-testid="request-decision"
            class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
          >
            <dt class="text-muted-foreground">
              Status
            </dt>
            <dd>{{ status?.label }}</dd>
            <template v-if="request.decidedAt">
              <dt class="text-muted-foreground">
                Decyzja
              </dt>
              <dd
                data-testid="request-decided"
                class="min-w-0 break-words"
              >
                {{ formatDateTime(request.decidedAt) }}<span v-if="request.decidedBy">, {{ request.decidedBy.username }}</span>
              </dd>
            </template>
            <template v-if="request.rejectionReason">
              <dt class="text-muted-foreground">
                Powód odrzucenia
              </dt>
              <dd
                data-testid="request-rejection-reason"
                class="min-w-0 break-words"
              >
                {{ request.rejectionReason }}
              </dd>
            </template>
            <template v-if="request.status === 'submitted'">
              <dt class="sr-only">
                Uprawnienia
              </dt>
              <dd class="col-span-2 text-muted-foreground">
                O zgłoszeniu decydują administrator i obsługa klienta.
              </dd>
            </template>
          </dl>
        </FormSection>

        <FormSection
          v-if="request.returnId"
          title="Zwrot"
          data-testid="request-return"
        >
          <p
            v-if="orderReturn === null"
            class="text-sm text-muted-foreground"
          >
            {{ orderFailed ? "Nie udało się wczytać zwrotu z zamówienia." : "Wczytywanie zwrotu…" }}
          </p>
          <dl
            v-else
            class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
          >
            <dt class="text-muted-foreground">
              Zwrot
            </dt>
            <dd data-testid="return-sequence">
              {{ orderReturn.sequence }} z {{ formatDateTime(orderReturn.registeredAt) }}
            </dd>
            <dt class="text-muted-foreground">
              Kwota
            </dt>
            <dd
              data-testid="return-amount"
              class="font-semibold tabular-nums"
            >
              {{ formatMoney(orderReturn.refund.amount, orderReturn.refund.currency) }}
            </dd>
            <dt class="text-muted-foreground">
              Pieniądze
            </dt>
            <dd
              data-testid="return-refund"
              class="flex flex-wrap items-center gap-2"
            >
              <template v-if="orderReturn.refund.completedAt">
                <Badge variant="success">
                  Zwrócone
                </Badge>
                <span class="text-muted-foreground">{{ formatDateTime(orderReturn.refund.completedAt) }}</span>
              </template>
              <template v-else>
                <Badge :variant="orderReturn.refund.overdue ? 'danger' : 'warning'">
                  {{ orderReturn.refund.overdue ? "Po terminie" : "Do zwrotu" }}
                </Badge>
                <span class="text-muted-foreground">do {{ formatDateTime(orderReturn.refund.dueAt) }}</span>
              </template>
            </dd>
            <dt class="text-muted-foreground">
              Towar
            </dt>
            <dd data-testid="return-restock">
              <Badge :variant="orderReturn.restock ? 'success' : 'neutral'">
                {{ orderReturn.restock ? "Przyjęty na stan" : "Czeka na przyjęcie" }}
              </Badge>
            </dd>
            <template v-if="correction || (documents.error.value && !documents.forbidden.value)">
              <dt class="text-muted-foreground">
                Korekta
              </dt>
              <dd
                v-if="!correction"
                data-testid="return-correction-error"
                class="text-muted-foreground"
              >
                Nie udało się wczytać dokumentów zamówienia.
              </dd>
              <dd v-else>
                <RouterLink
                  data-testid="return-correction"
                  class="rounded-sm font-bold text-heading hover:underline"
                  :to="{ name: 'invoice', params: { invoiceId: correction.invoiceId } }"
                >
                  {{ correction.number }}
                </RouterLink>
              </dd>
            </template>
          </dl>
        </FormSection>

        <FormSection title="Zamówienie">
          <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm">
            <dt class="text-muted-foreground">
              Numer
            </dt>
            <dd>
              <RouterLink
                data-testid="request-order-link"
                class="rounded-sm font-bold text-heading hover:underline"
                :to="{ name: 'order-detail', params: { orderId: request.orderId } }"
              >
                {{ request.orderNumber }}
              </RouterLink>
            </dd>
            <dt class="text-muted-foreground">
              Status
            </dt>
            <dd>
              <Badge
                data-testid="request-order-status"
                :variant="statusLabel(request.orderStatus).variant"
              >
                {{ statusLabel(request.orderStatus).label }}
              </Badge>
            </dd>
          </dl>
        </FormSection>
      </div>

      <div class="flex min-w-0 flex-col gap-3 xl:col-start-1 xl:row-start-1">
        <FormSection
          title="Zgłaszający"
          data-testid="request-customer"
        >
          <p
            v-if="order === null"
            data-testid="request-customer-state"
            class="text-sm text-muted-foreground"
          >
            {{ orderFailed ? "Nie udało się wczytać danych klienta z zamówienia." : "Wczytywanie danych klienta…" }}
          </p>
          <dl
            v-else
            class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
          >
            <dt class="text-muted-foreground">
              Klient
            </dt>
            <dd class="min-w-0 break-words">
              <RouterLink
                v-if="order.customerId && canViewCustomers(auth.staff)"
                data-testid="request-customer-link"
                class="rounded-sm font-semibold text-heading hover:underline"
                :to="{ name: 'customer', params: { customerId: order.customerId } }"
              >
                {{ order.fullName }}
              </RouterLink>
              <span
                v-else
                data-testid="request-customer-name"
              >{{ order.fullName }}</span>
            </dd>
            <dt class="text-muted-foreground">
              E-mail
            </dt>
            <dd
              data-testid="request-customer-email"
              class="min-w-0 break-all"
            >
              {{ order.email }}
            </dd>
            <dt class="text-muted-foreground">
              Telefon
            </dt>
            <dd class="tabular-nums">
              {{ order.phone || "—" }}
            </dd>
            <dt class="text-muted-foreground">
              Dostarczone
            </dt>
            <dd data-testid="request-delivered-at">
              {{ order.deliveredAt ? formatDateTime(order.deliveredAt) : "—" }}
            </dd>
          </dl>
        </FormSection>

        <FormSection title="Zgłoszenie">
          <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm">
            <dt class="text-muted-foreground">
              Rodzaj
            </dt>
            <dd data-testid="request-kind">
              {{ kindLabel(request.kind) }}
            </dd>
            <dt class="text-muted-foreground">
              Powód
            </dt>
            <dd data-testid="request-reason">
              {{ reasonLabel(request.reason) }}
            </dd>
            <dt class="text-muted-foreground">
              Opis
            </dt>
            <dd
              data-testid="request-description"
              class="min-w-0 break-words whitespace-pre-line"
            >
              {{ request.description ?? "—" }}
            </dd>
            <dt class="text-muted-foreground">
              Zgłoszone
            </dt>
            <dd data-testid="request-submitted-at">
              {{ formatDateTime(request.submittedAt) }}
            </dd>
          </dl>
        </FormSection>

        <FormSection title="Pozycje">
          <div
            role="region"
            aria-label="Pozycje zgłoszenia"
            tabindex="0"
            class="overflow-x-auto"
          >
            <table class="w-full caption-bottom text-sm">
              <TableHeader>
                <TableRow>
                  <TableHead :class="HEAD">
                    Produkt
                  </TableHead>
                  <TableHead :class="[HEAD, 'text-right']">
                    Zamówione
                  </TableHead>
                  <TableHead :class="[HEAD, 'text-right']">
                    Zwrócone dotąd
                  </TableHead>
                  <TableHead :class="[HEAD, 'text-right']">
                    Zgłoszone
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow
                  v-for="line in request.lines"
                  :key="line.variantId"
                  data-testid="request-line"
                >
                  <TableCell class="px-2 py-3 whitespace-normal">
                    <div class="flex items-start gap-3">
                      <img
                        v-if="orderLine(line.variantId)?.image && thumbnailSources(orderLine(line.variantId)!.image!.variants)"
                        data-testid="request-line-image"
                        class="size-9 shrink-0 rounded-md object-cover"
                        :src="thumbnailSources(orderLine(line.variantId)!.image!.variants)!.src"
                        :srcset="thumbnailSources(orderLine(line.variantId)!.image!.variants)!.srcset"
                        sizes="36px"
                        width="36"
                        height="36"
                        :alt="orderLine(line.variantId)!.image!.alt"
                      >
                      <span
                        v-else
                        class="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
                      >
                        <ImageIcon
                          class="size-4"
                          aria-hidden="true"
                        />
                      </span>
                      <span class="min-w-0">
                        <span class="block">{{ lineName(line) }}</span>
                        <span
                          v-if="orderLine(line.variantId)?.sku"
                          data-testid="request-line-sku"
                          class="block text-xs text-muted-foreground"
                        >SKU: {{ orderLine(line.variantId)!.sku }}</span>
                      </span>
                    </div>
                  </TableCell>
                  <TableCell class="px-2 text-right tabular-nums">
                    {{ line.orderedQuantity }}
                  </TableCell>
                  <TableCell class="px-2 text-right tabular-nums">
                    {{ line.returnedQuantity }}
                  </TableCell>
                  <TableCell class="px-2 text-right font-semibold tabular-nums">
                    {{ line.requestedQuantity }}
                  </TableCell>
                </TableRow>
              </TableBody>
            </table>
          </div>
          <p
            v-if="request.quoteAmount !== null"
            data-testid="request-quote"
            class="text-sm"
          >
            Kwota zwrotu zgłoszonych sztuk: <span class="font-semibold tabular-nums">{{ formatMoney(request.quoteAmount, request.currency) }}</span>
          </p>
        </FormSection>

        <FormSection title="Historia">
          <!-- The activity of Paces, as the timeline of an order: the time on the left, a dot on a dashed line, the entry. -->
          <ol
            data-testid="request-history"
            class="flex flex-col"
          >
            <li
              v-for="entry in history"
              :key="entry.key"
              :data-testid="`history-${entry.key}`"
              class="group flex gap-x-3"
            >
              <div class="w-15 shrink-0 pt-0.5 text-right md:w-25">
                <time
                  :datetime="entry.at"
                  class="text-xs text-muted-foreground"
                >{{ formatDateTime(entry.at) }}</time>
              </div>
              <div
                aria-hidden="true"
                class="relative -ms-px after:absolute after:start-1/2 after:top-4 after:bottom-0 after:w-px after:border-e after:border-dashed after:border-separator group-last:after:hidden"
              >
                <div class="relative z-10 flex items-center justify-center pt-1">
                  <span :class="['size-3.5 rounded-full', entry.key === 'submitted' ? 'bg-muted-foreground' : 'bg-primary']" />
                </div>
              </div>
              <div class="flex min-w-0 flex-1 flex-col gap-1 pb-7.5 group-last:pb-0">
                <span class="text-sm font-semibold">
                  <RouterLink
                    v-if="entry.invoiceId"
                    class="rounded-sm hover:underline"
                    :to="{ name: 'invoice', params: { invoiceId: entry.invoiceId } }"
                  >{{ entry.title }}</RouterLink>
                  <template v-else>{{ entry.title }}</template>
                </span>
                <p
                  v-if="entry.actor"
                  class="text-sm"
                >
                  <span class="text-muted-foreground">Kto: </span>{{ entry.actor }}
                </p>
                <p
                  v-if="entry.note"
                  class="text-sm break-words whitespace-pre-line"
                >
                  {{ entry.note }}
                </p>
              </div>
            </li>
          </ol>
        </FormSection>
      </div>
    </div>

    <Dialog
      :open="dialogOpen"
      @update:open="onOpenChange"
    >
      <DialogContent
        :data-testid="shown === 'accept' ? 'accept-dialog' : 'reject-dialog'"
        :class="DIALOG_CLASS"
        @open-auto-focus="focusFirst"
        @close-auto-focus="onCloseAutoFocus"
      >
        <DialogHeader>
          <DialogTitle>{{ shown === "accept" ? "Przyjąć" : "Odrzucić" }} zgłoszenie <span class="whitespace-nowrap">{{ request?.number ?? "" }}</span>?</DialogTitle>
          <DialogDescription v-if="shown === 'accept'">
            Przyjęte sztuki staną się zwrotem zamówienia: z płatnością do zwrotu, korektą faktury i przyjęciem na stan. Klient dostanie e-mail o zwrocie.
          </DialogDescription>
          <DialogDescription v-else>
            Zamówienie się nie zmieni. Klient dostanie e-mail z powodem odrzucenia.
          </DialogDescription>
        </DialogHeader>
        <Alert
          v-if="dialogMessage"
          ref="dialogAlert"
          data-testid="decision-error"
          variant="destructive"
          tabindex="-1"
        >
          <AlertDescription>{{ dialogMessage }}</AlertDescription>
        </Alert>
        <template v-if="shown === 'accept'">
          <fieldset class="flex flex-col gap-3">
            <legend class="mb-2 text-sm font-medium">
              Przyjmowane sztuki
            </legend>
            <div
              v-for="(line, index) in lines"
              :key="line.variantId"
              class="flex flex-col gap-1.5"
            >
              <Label :for="`accept-quantity-${index}`">
                {{ lineName(line) }}
              </Label>
              <Input
                :id="`accept-quantity-${index}`"
                v-model="pieces[index]"
                data-testid="accept-quantity"
                inputmode="numeric"
                class="w-28"
                :readonly="sending"
                autocomplete="off"
                :aria-invalid="fieldErrors[`lines[${index}].quantity`] ? 'true' : undefined"
                :aria-describedby="fieldErrors[`lines[${index}].quantity`] ? `accept-quantity-${index}-hint accept-quantity-${index}-error` : `accept-quantity-${index}-hint`"
                @input="onPiecesInput()"
                @keydown.enter.prevent="submit()"
              />
              <p
                :id="`accept-quantity-${index}-hint`"
                class="text-sm text-muted-foreground"
              >
                z {{ line.requestedQuantity }} zgłoszonych szt.
              </p>
              <p
                v-if="fieldErrors[`lines[${index}].quantity`]"
                :id="`accept-quantity-${index}-error`"
                data-form-error
                class="text-sm text-status-danger"
              >
                {{ fieldErrors[`lines[${index}].quantity`] }}
              </p>
            </div>
          </fieldset>
          <p
            data-testid="accept-quote"
            class="text-sm"
            aria-live="polite"
            aria-atomic="true"
          >
            <template v-if="quote.state === 'quoted'">
              Kwota zwrotu: <span class="font-semibold tabular-nums">{{ formatMoney(quote.amount, quote.currency) }}</span>
            </template>
            <template v-else-if="quote.state === 'error'">
              <span class="text-status-danger">{{ quote.message }}</span>
            </template>
            <template v-else>
              Liczymy kwotę zwrotu…
            </template>
          </p>
        </template>
        <div class="flex flex-col gap-1.5">
          <Label for="decision-text">
            {{ shown === "accept" ? "Notatka zwrotu (wymagana)" : "Powód odrzucenia (wymagany)" }}
          </Label>
          <Input
            id="decision-text"
            ref="textInput"
            :model-value="shown === 'accept' ? note : reason"
            data-testid="decision-text"
            :maxlength="utf16MaxLength(TEXT_MAX_LENGTH)"
            :readonly="sending"
            autocomplete="off"
            :aria-invalid="textError !== null ? 'true' : undefined"
            :aria-describedby="textError !== null ? 'decision-text-error' : undefined"
            @update:model-value="(value: string | number) => (shown === 'accept' ? (note = String(value)) : (reason = String(value)))"
            @keydown.enter.prevent="submit()"
          />
          <p
            v-if="textError"
            id="decision-text-error"
            data-testid="decision-text-error"
            data-form-error
            class="text-sm text-status-danger"
          >
            {{ textError }}
          </p>
        </div>
        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            data-testid="decision-cancel"
            @click="dismissDialog()"
          >
            Wróć
          </Button>
          <Button
            type="button"
            :variant="shown === 'accept' ? 'interface' : 'destructive'"
            data-testid="decision-submit"
            :aria-disabled="sending ? 'true' : undefined"
            @click="submit()"
          >
            {{ shown === "accept" ? "Przyjmij zgłoszenie" : "Odrzuć zgłoszenie" }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </div>
</template>
