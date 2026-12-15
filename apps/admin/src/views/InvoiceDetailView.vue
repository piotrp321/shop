<script setup lang="ts">
import { Download, FileCheck, FileCode, Mail, Pencil, Printer, RefreshCw } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { RouterLink, useRoute } from "vue-router";
import { toast } from "vue-sonner";
import { can } from "@/auth/permissions";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { saveFile } from "@/csv/csvExport";
import BuyerCorrectionDialog from "@/invoices/BuyerCorrectionDialog.vue";
import { documentKindLabel, ksefStatusLabel } from "@/invoices/format";
import { type InvoiceFile, NOT_FOUND_MESSAGE, useInvoiceDetail } from "@/invoices/useInvoiceDetail";
import { focusAfterAction } from "@/lib/focus";
import { nameOrRemoved, REMOVED_NAME } from "@/lib/personalData";
import { formatDateTime, formatMoney, formatRate } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";

/**
 * The card of a document (docs/features/invoicing/spec.md, F15): the copy of the document, its state in KSeF, the
 * documents of its order and the actions the API allows (`actions`). The panel computes nothing.
 */
const route = useRoute();
const invoiceId = () => String(route.params.invoiceId);
const detail = useInvoiceDetail(invoiceId);
const auth = useAuthStore();
// The link to the card of the customer is for the roles that open it (the route checks it again).
const seesOrders = computed(() => can(auth.staff, "orders.view"));
const showCustomerLink = computed(() => invoice.value?.customerId != null && can(auth.staff, "customers.view"));
const { invoice, loading, error, forbidden, notFound, busy } = detail;

const HEAD = "px-2 text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase";

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const actionsCard = ref<InstanceType<typeof FormSection> | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);
const correctionButton = ref<InstanceType<typeof Button> | null>(null);
const correction = ref<InstanceType<typeof BuyerCorrectionDialog> | null>(null);

const title = computed(() => {
  if (invoice.value) {
    return `${documentKindLabel(invoice.value.kind, invoice.value.correctionKind)} ${invoice.value.number}`;
  }
  if (notFound.value) {
    return "Nie znaleziono dokumentu";
  }
  return error.value ? "Nie udało się wczytać dokumentu" : "Dokument";
});
const crumbs = computed(() => [
  seesOrders.value ? { label: "Zamówienia", to: { name: "orders" } } : { label: "Zamówienia" },
  { label: "Faktury", to: { name: "invoices" } },
  { label: invoice.value?.number ?? "Dokument" },
]);
const showSkeleton = computed(() => invoice.value === null && loading.value && error.value === null && !notFound.value);
const ksef = computed(() => (invoice.value ? ksefStatusLabel(invoice.value.ksef.status) : null));
// The API lists every document of the order; the card shows the others.
const otherDocuments = computed(() => invoice.value?.related.filter((document) => document.invoiceId !== invoice.value?.invoiceId) ?? []);
const hasActions = computed(() => invoice.value !== null && (invoice.value.actions.resendEmail || invoice.value.actions.retryKsef || invoice.value.actions.correctBuyer));

/** A day of the API (`YYYY-MM-DD`) as the panel writes days (`2.12.2026`). */
function formatDay(day: string): string {
  const [year, month, date] = day.split("-");
  return year && month && date ? `${Number(date)}.${Number(month)}.${year}` : day;
}

function elementOf(target: { $el: unknown } | null): HTMLElement | null {
  return (target?.$el as HTMLElement | undefined) ?? null;
}

const actionsHeading = () => actionsCard.value?.heading ?? header.value?.heading ?? null;

// After a retry the button is gone when it worked, so the focus goes to the H1; when it failed again the button stays.
async function retryLoad(): Promise<void> {
  const trigger = elementOf(retryButton.value);
  await detail.retry();
  await nextTick();
  focusAfterAction(trigger, header.value?.heading ?? null);
}

// Files: one read at a time; a refusal is said next to the buttons (aria-live).
const downloading = ref<InvoiceFile | null>(null);
const fileError = ref<string | null>(null);

async function download(kind: InvoiceFile): Promise<void> {
  if (downloading.value !== null) {
    return;
  }
  downloading.value = kind;
  fileError.value = null;
  const result = await detail.file(kind);
  downloading.value = null;
  if ("error" in result) {
    fileError.value = result.error;
    return;
  }
  saveFile(result.file, result.fileName);
}

/** How long the address of the printed PDF lives: the tab has long loaded it, and the viewer prints from its own copy. */
const PRINT_URL_LIFETIME_MS = 60_000;

/**
 * „Drukuj”: the tab is opened at the click (a popup the browser allows only in the handler of a click), the PDF is read
 * with the same request as „Pobierz PDF” and shown in that tab from a `blob:` address, where the browser prints it. A
 * failure closes the tab and is said next to the buttons.
 */
async function print(): Promise<void> {
  if (downloading.value !== null) {
    return;
  }
  const tab = window.open("", "_blank");
  fileError.value = null;
  if (tab === null) {
    fileError.value = "Przeglądarka zablokowała nową kartę. Zezwól tej stronie na wyskakujące okna albo pobierz PDF.";
    return;
  }
  tab.opener = null;
  downloading.value = "pdf";
  const result = await detail.file("pdf");
  downloading.value = null;
  if ("error" in result) {
    tab.close();
    fileError.value = result.error;
    return;
  }
  const url = URL.createObjectURL(result.file);
  tab.location.href = url;
  setTimeout(() => URL.revokeObjectURL(url), PRINT_URL_LIFETIME_MS);
}

// The email and the KSeF retry: a confirmation whose refusal is said in the dialog.
type Confirmed = "email" | "ksef";
const confirming = ref<Confirmed | null>(null);
const confirmError = ref<string | null>(null);
const confirmOpen = computed({
  get: () => confirming.value !== null,
  set: (open: boolean) => {
    if (!open && !busy.value) {
      confirming.value = null;
    }
  },
});

function ask(action: Confirmed): void {
  confirmError.value = null;
  confirming.value = action;
}

const confirmTexts = computed(() => {
  const number = invoice.value?.number ?? "";
  return confirming.value === "ksef"
    ? {
        title: `Wysłać ponownie ${number} do KSeF?`,
        description: "Dokument wróci do kolejki KSeF z tą samą treścią i numerem. Wysyłka zajmie chwilę.",
        confirmLabel: "Ponów wysyłkę do KSeF",
      }
    : {
        title: `Wysłać ponownie ${number}?`,
        description: `Nabywca dostanie e-mail z PDF dokumentu na adres ${invoice.value?.buyerEmail ?? "z zamówienia"}.`,
        confirmLabel: "Wyślij e-mail",
      };
});

async function confirmAction(): Promise<void> {
  const action = confirming.value;
  if (action === null || busy.value) {
    return;
  }
  confirmError.value = null;
  const result = action === "email" ? await detail.resendEmail() : await detail.retryKsef();
  switch (result.status) {
    case "done":
      confirming.value = null;
      toast.success(result.message ?? "Gotowe.");
      break;
    case "failed":
    case "unknown":
      confirmError.value = result.message;
      break;
    case "ignored":
      confirming.value = null;
      break;
  }
}

function startCorrection(): void {
  if (invoice.value !== null && !busy.value) {
    correction.value?.start(invoice.value);
  }
}

function correctionDone(result: "saved" | "conflict", message: string | null): void {
  if (result === "saved") {
    toast.success("Korekta wystawiona. Nowe dokumenty są w „Dokumentach powiązanych”.");
  } else if (message !== null) {
    toast.error(message);
  }
}

// The window gave the focus back: to its button while it is there, else to the heading of the card of the actions.
function correctionClosed(): void {
  void nextTick(() => focusAfterAction(elementOf(correctionButton.value), actionsHeading()));
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      :title="title"
      :crumbs="crumbs"
    >
      <template
        v-if="ksef"
        #status
      >
        <Badge
          data-testid="ksef-status"
          :variant="ksef.variant"
        >
          KSeF: {{ ksef.label }}
        </Badge>
      </template>
    </PageHeader>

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
            :to="{ name: 'invoices' }"
          >
            Wróć do listy faktur
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>

    <Alert
      v-if="error"
      data-testid="invoice-error"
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
      data-testid="invoice-loading"
      class="h-80 w-full"
    />

    <!-- The grid of Paces from 1280 px: the document of three quarters on the left, the side cards of one quarter on the
         right. Below that one column with the side one above, which is the order of the source (and of Tab), as in the
         order details. -->
    <div
      v-if="invoice"
      class="grid gap-3 xl:grid-cols-4 xl:items-start"
    >
      <div
        data-testid="invoice-side"
        class="flex min-w-0 flex-col gap-3 xl:col-start-4 xl:row-start-1"
      >
        <FormSection
          ref="actionsCard"
          title="Pliki i akcje"
        >
          <div class="flex flex-col gap-2.5">
            <Button
              type="button"
              class="w-full"
              data-testid="print"
              :aria-disabled="downloading !== null ? 'true' : undefined"
              @click="print"
            >
              <Printer aria-hidden="true" />
              Drukuj
            </Button>
            <Button
              type="button"
              variant="outline"
              class="w-full"
              data-testid="download-pdf"
              :aria-disabled="downloading !== null ? 'true' : undefined"
              @click="download('pdf')"
            >
              <Download aria-hidden="true" />
              Pobierz PDF
            </Button>
            <Button
              type="button"
              variant="outline"
              class="w-full"
              data-testid="download-xml"
              :aria-disabled="downloading !== null ? 'true' : undefined"
              @click="download('xml')"
            >
              <FileCode aria-hidden="true" />
              Pobierz XML
            </Button>
            <Button
              v-if="invoice.actions.downloadUpo"
              type="button"
              variant="outline"
              class="w-full"
              data-testid="download-upo"
              :aria-disabled="downloading !== null ? 'true' : undefined"
              @click="download('upo')"
            >
              <FileCheck aria-hidden="true" />
              Pobierz UPO
            </Button>
            <template v-if="hasActions">
              <Button
                v-if="invoice.actions.resendEmail"
                type="button"
                variant="outline"
                class="w-full"
                data-testid="resend-email"
                :aria-disabled="busy ? 'true' : undefined"
                @click="ask('email')"
              >
                <Mail aria-hidden="true" />
                Wyślij ponownie e-mail
              </Button>
              <Button
                v-if="invoice.actions.retryKsef"
                type="button"
                variant="outline"
                class="w-full"
                data-testid="retry-ksef"
                :aria-disabled="busy ? 'true' : undefined"
                @click="ask('ksef')"
              >
                <RefreshCw aria-hidden="true" />
                Ponów wysyłkę do KSeF
              </Button>
              <Button
                v-if="invoice.actions.correctBuyer"
                ref="correctionButton"
                type="button"
                variant="outline"
                class="w-full"
                data-testid="correct-buyer"
                :aria-disabled="busy ? 'true' : undefined"
                @click="startCorrection"
              >
                <Pencil aria-hidden="true" />
                Popraw dane nabywcy
              </Button>
            </template>
          </div>
          <!-- Always in the page, so that the refusal is read when it appears; without one it takes no space. -->
          <p
            aria-live="polite"
            data-testid="file-error"
            class="text-sm text-status-danger"
            :class="{ 'sr-only': fileError === null }"
          >
            {{ fileError ?? "" }}
          </p>
        </FormSection>

        <FormSection title="KSeF">
          <dl
            data-testid="ksef"
            class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
          >
            <dt class="text-muted-foreground">
              Status
            </dt>
            <dd>{{ ksef?.label }}</dd>
            <template v-if="invoice.ksef.number">
              <dt class="col-span-2 text-muted-foreground">
                Numer KSeF
              </dt>
              <dd
                data-testid="ksef-number"
                class="col-span-2 -mt-1 min-w-0 break-all"
              >
                {{ invoice.ksef.number }}
              </dd>
            </template>
            <template v-if="invoice.ksef.acceptedAt">
              <dt class="text-muted-foreground">
                Przyjęty
              </dt>
              <dd data-testid="ksef-accepted-at">
                {{ formatDateTime(invoice.ksef.acceptedAt) }}
              </dd>
            </template>
            <template v-if="invoice.ksef.reference">
              <dt class="col-span-2 text-muted-foreground">
                Numer referencyjny
              </dt>
              <dd
                data-testid="ksef-reference"
                class="col-span-2 -mt-1 min-w-0 break-all"
              >
                {{ invoice.ksef.reference }}
              </dd>
            </template>
          </dl>
          <p
            v-if="invoice.ksef.error"
            data-testid="ksef-error"
            class="text-sm break-words text-status-danger"
          >
            Błąd {{ invoice.ksef.error.code }}: {{ invoice.ksef.error.description }}
          </p>
        </FormSection>

        <FormSection title="Dokumenty powiązane">
          <ul
            v-if="otherDocuments.length > 0"
            data-testid="related"
            class="flex flex-col gap-3 text-sm"
          >
            <li
              v-for="document in otherDocuments"
              :key="document.invoiceId"
              data-testid="related-document"
              class="flex flex-col gap-0.5"
            >
              <span class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                <RouterLink
                  class="rounded-sm font-semibold break-all text-interface underline underline-offset-4"
                  :to="{ name: 'invoice', params: { invoiceId: document.invoiceId } }"
                >{{ document.number }}</RouterLink>
                <span class="whitespace-nowrap tabular-nums">{{ formatMoney(document.totalGross, document.currency) }}</span>
              </span>
              <span class="text-xs text-muted-foreground">
                {{ documentKindLabel(document.kind, document.correctionKind) }}, {{ formatDateTime(document.issuedAt) }}, KSeF: {{ ksefStatusLabel(document.ksefStatus).label }}
              </span>
            </li>
          </ul>
          <p
            v-else
            data-testid="related-empty"
            class="text-sm text-muted-foreground"
          >
            Zamówienie nie ma innych dokumentów.
          </p>
        </FormSection>
      </div>

      <div
        data-testid="invoice-main"
        class="flex min-w-0 flex-col gap-3 xl:col-span-3 xl:col-start-1 xl:row-start-1"
      >
        <!-- One document in the layout of the PDF: the header, the parties and the dates, the lines, the rates and the totals. -->
        <section
          aria-labelledby="invoice-document-heading"
          data-testid="invoice-document"
          class="flex flex-col gap-6 rounded-lg bg-card p-5 text-card-foreground md:p-7.5"
        >
          <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-separator pb-5">
            <h2
              id="invoice-document-heading"
              class="text-base font-semibold text-heading"
            >
              {{ documentKindLabel(invoice.kind, invoice.correctionKind) }}
            </h2>
            <p
              data-testid="document-number"
              class="text-lg font-bold break-all text-heading"
            >
              {{ invoice.number }}
            </p>
          </div>

          <div class="grid gap-6 md:grid-cols-3">
            <div>
              <h3 class="mb-2.5 text-2xs font-bold tracking-wide text-muted-foreground uppercase">
                Sprzedawca
              </h3>
              <address
                data-testid="seller"
                class="text-sm break-words not-italic"
              >
                <span class="block font-semibold">{{ invoice.seller.name }}</span>
                <span class="block">NIP {{ invoice.seller.nip }}</span>
                <span class="block">{{ invoice.seller.street }}</span>
                <span class="block">{{ invoice.seller.postalCode }} {{ invoice.seller.city }}</span>
              </address>
            </div>
            <div>
              <h3 class="mb-2.5 text-2xs font-bold tracking-wide text-muted-foreground uppercase">
                Nabywca
              </h3>
              <p
                v-if="invoice.buyer.type === 'removed'"
                data-testid="buyer"
                class="text-sm text-muted-foreground"
              >
                {{ REMOVED_NAME }}
              </p>
              <address
                v-else
                data-testid="buyer"
                class="text-sm break-words not-italic"
              >
                <span class="block font-semibold">{{ nameOrRemoved(invoice.buyer.name) }}</span>
                <span
                  v-if="invoice.buyer.nip"
                  class="block"
                >NIP {{ invoice.buyer.nip }}</span>
                <span class="block">{{ invoice.buyer.street }}</span>
                <span class="block">{{ invoice.buyer.postalCode }} {{ invoice.buyer.city }}</span>
                <span
                  v-if="invoice.buyerEmail"
                  data-testid="buyer-email"
                  class="mt-1 block"
                >{{ invoice.buyerEmail }}</span>
              </address>
              <RouterLink
                v-if="showCustomerLink"
                data-testid="customer-link"
                class="mt-2 inline-block rounded-sm text-sm text-interface underline underline-offset-4"
                :to="{ name: 'customer', params: { customerId: invoice.customerId as string } }"
              >
                Karta klienta
              </RouterLink>
            </div>
            <div>
              <h3 class="mb-2.5 text-2xs font-bold tracking-wide text-muted-foreground uppercase">
                Daty i zamówienie
              </h3>
              <dl
                data-testid="document"
                class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
              >
                <dt class="text-muted-foreground">
                  Zamówienie
                </dt>
                <dd>
                  <RouterLink
                    v-if="seesOrders"
                    data-testid="order-link"
                    class="rounded-sm text-interface underline underline-offset-4"
                    :to="{ name: 'order-detail', params: { orderId: invoice.orderId } }"
                  >
                    {{ invoice.orderNumber }}
                  </RouterLink>
                  <span
                    v-else
                    data-testid="order-number"
                  >{{ invoice.orderNumber }}</span>
                </dd>
                <dt class="text-muted-foreground">
                  Data wystawienia
                </dt>
                <dd data-testid="issued-at">
                  {{ formatDateTime(invoice.issuedAt) }}
                </dd>
                <dt class="text-muted-foreground">
                  Data sprzedaży
                </dt>
                <dd data-testid="sale-date">
                  {{ formatDay(invoice.saleDate) }}
                </dd>
                <template v-if="invoice.paidAt">
                  <dt class="text-muted-foreground">
                    Zapłacono
                  </dt>
                  <dd>{{ formatDateTime(invoice.paidAt) }}</dd>
                </template>
                <template v-if="invoice.corrected">
                  <dt class="text-muted-foreground">
                    Korygowany dokument
                  </dt>
                  <dd>
                    <RouterLink
                      data-testid="corrected-link"
                      class="rounded-sm break-all text-interface underline underline-offset-4"
                      :to="{ name: 'invoice', params: { invoiceId: invoice.corrected.invoiceId } }"
                    >
                      {{ invoice.corrected.number }}
                    </RouterLink>
                  </dd>
                </template>
                <template v-if="invoice.correctionReason">
                  <dt class="text-muted-foreground">
                    Przyczyna korekty
                  </dt>
                  <dd
                    data-testid="correction-reason"
                    class="min-w-0 break-words"
                  >
                    {{ invoice.correctionReason }}
                  </dd>
                </template>
              </dl>
            </div>
          </div>

          <div
            role="region"
            aria-label="Pozycje dokumentu"
            tabindex="0"
            class="overflow-x-auto"
          >
            <table
              data-testid="lines"
              class="w-full caption-bottom text-sm"
            >
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead :class="HEAD">
                    Nazwa
                  </TableHead>
                  <TableHead :class="[HEAD, 'text-right']">
                    Ilość
                  </TableHead>
                  <TableHead :class="[HEAD, 'hidden text-right sm:table-cell']">
                    Cena brutto
                  </TableHead>
                  <TableHead :class="[HEAD, 'hidden text-right sm:table-cell']">
                    Rabat
                  </TableHead>
                  <TableHead :class="[HEAD, 'hidden text-right sm:table-cell']">
                    VAT
                  </TableHead>
                  <TableHead :class="[HEAD, 'text-right']">
                    Wartość brutto
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow
                  v-for="(line, index) in invoice.lines"
                  :key="index"
                  data-testid="line-row"
                >
                  <TableCell class="px-2 py-3 whitespace-normal">
                    <span
                      data-testid="line-name"
                      class="font-semibold break-words"
                    >{{ line.name }}</span>
                    <div class="mt-1 flex flex-col text-xs text-muted-foreground sm:hidden">
                      <span>Cena brutto: {{ formatMoney(line.unitGross, invoice.currency) }}</span>
                      <span v-if="line.discount !== 0">Rabat: −{{ formatMoney(line.discount, invoice.currency) }}</span>
                      <span>VAT: {{ formatRate(line.rateBp) }}</span>
                    </div>
                  </TableCell>
                  <TableCell class="px-2 py-3 text-right tabular-nums">
                    {{ line.quantity }}
                  </TableCell>
                  <TableCell class="hidden px-2 py-3 text-right whitespace-nowrap tabular-nums sm:table-cell">
                    {{ formatMoney(line.unitGross, invoice.currency) }}
                  </TableCell>
                  <TableCell class="hidden px-2 py-3 text-right whitespace-nowrap tabular-nums sm:table-cell">
                    {{ line.discount === 0 ? "—" : `−${formatMoney(line.discount, invoice.currency)}` }}
                  </TableCell>
                  <TableCell class="hidden px-2 py-3 text-right whitespace-nowrap tabular-nums sm:table-cell">
                    {{ formatRate(line.rateBp) }}
                  </TableCell>
                  <TableCell class="px-2 py-3 text-right font-semibold whitespace-nowrap tabular-nums">
                    <span data-testid="line-gross">{{ formatMoney(line.gross, invoice.currency) }}</span>
                  </TableCell>
                </TableRow>
              </TableBody>
            </table>
          </div>
          <div class="flex flex-col gap-6 md:flex-row md:items-start md:justify-between">
            <div
              role="region"
              aria-label="Podsumowanie według stawek VAT"
              tabindex="0"
              class="min-w-0 flex-1 overflow-x-auto"
            >
              <table
                data-testid="rates"
                class="w-full caption-bottom text-sm"
              >
                <TableHeader>
                  <TableRow class="hover:bg-transparent">
                    <TableHead :class="HEAD">
                      Stawka
                    </TableHead>
                    <TableHead :class="[HEAD, 'text-right']">
                      Netto
                    </TableHead>
                    <TableHead :class="[HEAD, 'text-right']">
                      VAT
                    </TableHead>
                    <TableHead :class="[HEAD, 'text-right']">
                      Brutto
                    </TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  <TableRow
                    v-for="rate in invoice.rates"
                    :key="rate.rateBp"
                    data-testid="rate-row"
                  >
                    <TableCell class="px-2 py-2 tabular-nums">
                      {{ formatRate(rate.rateBp) }}
                    </TableCell>
                    <TableCell class="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                      {{ formatMoney(rate.net, invoice.currency) }}
                    </TableCell>
                    <TableCell class="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                      {{ formatMoney(rate.vat, invoice.currency) }}
                    </TableCell>
                    <TableCell class="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                      {{ formatMoney(rate.gross, invoice.currency) }}
                    </TableCell>
                  </TableRow>
                </TableBody>
              </table>
            </div>
            <dl
              class="grid grid-cols-[auto_auto] gap-x-6 gap-y-1 shrink-0 text-sm"
              data-testid="totals"
            >
              <dt class="text-muted-foreground">
                Netto
              </dt>
              <dd class="text-right tabular-nums">
                {{ formatMoney(invoice.totalNet, invoice.currency) }}
              </dd>
              <dt class="text-muted-foreground">
                VAT
              </dt>
              <dd class="text-right tabular-nums">
                {{ formatMoney(invoice.totalVat, invoice.currency) }}
              </dd>
              <dt class="font-bold">
                Brutto
              </dt>
              <dd
                data-testid="total-gross"
                class="text-right font-bold tabular-nums"
              >
                {{ formatMoney(invoice.totalGross, invoice.currency) }}
              </dd>
            </dl>
          </div>
        </section>
      </div>
    </div>

    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="confirmTexts.title"
      :description="confirmTexts.description"
      :confirm-label="confirmTexts.confirmLabel"
      :close-on-confirm="false"
      :busy="busy"
      :error="confirmError"
      :fallback-focus="actionsHeading()"
      @confirm="confirmAction"
    />

    <BuyerCorrectionDialog
      ref="correction"
      :correct="detail.correctBuyer"
      @done="correctionDone"
      @closed="correctionClosed"
    />
  </div>
</template>
