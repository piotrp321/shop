"use client";

import { useEffect, useState } from "react";
import { type CustomerInvoice, downloadInvoicePdf, loadOrderInvoices } from "@/api/client";
import { formatPrice } from "@/catalog/format-price";
import { navigateTo } from "@/checkout/navigate";
import { Panel, PanelTitle } from "@/components/ScreenLayout";
import { Button } from "@/components/ui/button";
import { LoadFailedAlert } from "./AccountScreen";
import { formatOrderMoment, loginHref } from "./order-format";

type State = { kind: "loading" } | { kind: "ready"; invoices: CustomerInvoice[] } | { kind: "failed" };

export const INVOICES_FAILED = "Nie udało się wczytać dokumentów. Spróbuj ponownie.";
const KIND_LABELS = { invoice: "Faktura", correction: "Faktura korygująca" } as const;
const DOWNLOAD_ERRORS = {
  not_found: "Nie ma takiego dokumentu.",
  rate_limited: "Pobrano za dużo dokumentów w krótkim czasie. Spróbuj ponownie za kilkanaście minut.",
  failed: "Nie udało się pobrać dokumentu. Spróbuj ponownie.",
} as const;

/** Saves a file the browser holds under its name, as a download. */
function save(file: Blob, fileName: string) {
  const url = URL.createObjectURL(file);
  const link = document.createElement("a");
  link.href = url;
  link.download = fileName;
  document.body.append(link);
  link.click();
  link.remove();
  // Some browsers read the file after the click returns: revoking the address at once would cancel the download.
  setTimeout(() => URL.revokeObjectURL(url), 10_000);
}

/**
 * The invoices and corrections of an order of the signed-in customer, oldest first, each with the download of its PDF
 * (docs/features/invoicing/spec.md, F13). An order without a document says so. A download that fails says why in a
 * live region and keeps the list; a session that is over takes the customer to the login and back to `returnTo`.
 */
export function OrderInvoices({ orderId, returnTo }: { orderId: string; returnTo: string }) {
  const [state, setState] = useState<State>({ kind: "loading" });
  const [attempt, setAttempt] = useState(0);
  const [downloading, setDownloading] = useState<string | null>(null);
  const [downloadError, setDownloadError] = useState("");

  useEffect(() => {
    let active = true;
    void loadOrderInvoices(orderId).then((result) => {
      if (!active) return;
      if (result.status === "unauthorized") {
        navigateTo(loginHref(returnTo));
        return;
      }
      // An order the API does not give has no documents: the order itself says it is not found.
      setState(result.status === "ok" ? { kind: "ready", invoices: result.data } : result.status === "not_found" ? { kind: "ready", invoices: [] } : { kind: "failed" });
    });
    return () => {
      active = false;
    };
  }, [orderId, returnTo, attempt]);

  async function download(invoice: CustomerInvoice) {
    if (downloading !== null) return;
    setDownloading(invoice.invoiceId);
    setDownloadError("");
    const result = await downloadInvoicePdf(invoice.invoiceId);
    setDownloading(null);
    if (result.status === "ok") {
      save(result.file, result.fileName);
    } else if (result.status === "unauthorized") {
      navigateTo(loginHref(returnTo));
    } else {
      setDownloadError(DOWNLOAD_ERRORS[result.status]);
    }
  }

  return (
    <Panel as="section" aria-labelledby="order-invoices" className="flex flex-col gap-3">
      <PanelTitle id="order-invoices">Faktury</PanelTitle>
      {state.kind === "loading" ? <p className="text-muted-foreground">Wczytywanie…</p> : null}
      {state.kind === "failed" ? (
        <LoadFailedAlert
          message={INVOICES_FAILED}
          onRetry={() => {
            setState({ kind: "loading" });
            setAttempt((current) => current + 1);
          }}
        />
      ) : null}
      {state.kind === "ready" && state.invoices.length === 0 ? (
        <p className="text-muted-foreground">Faktura pojawi się po wysłaniu zamówienia.</p>
      ) : null}
      {state.kind === "ready" && state.invoices.length > 0 ? (
        <ul aria-label="Dokumenty zamówienia" className="flex flex-col">
          {state.invoices.map((invoice) => (
            <li key={invoice.invoiceId} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-border py-3.5 text-sm last:border-b-0">
              <span className="flex min-w-0 flex-col">
                <span className="font-semibold break-words">
                  {KIND_LABELS[invoice.kind]} {invoice.number}
                </span>
                <span className="text-muted-foreground">
                  {formatOrderMoment(invoice.issuedAt)} · {formatPrice(invoice.totalGross, invoice.currency)}
                </span>
              </span>
              <Button
                type="button"
                variant="outline"
                size="sm"
                aria-disabled={downloading !== null}
                onClick={() => void download(invoice)}
              >
                {downloading === invoice.invoiceId ? "Pobieranie…" : "Pobierz PDF"}
                <span className="sr-only">: {KIND_LABELS[invoice.kind].toLowerCase()} {invoice.number}</span>
              </Button>
            </li>
          ))}
        </ul>
      ) : null}
      <p role="alert" aria-live="assertive" className="text-sm text-destructive empty:hidden">
        {downloadError}
      </p>
    </Panel>
  );
}
