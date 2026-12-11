"use client";

import { ChevronDownIcon, Undo2Icon, XIcon } from "lucide-react";
import { type FormEvent, type RefObject, useEffect, useRef, useState } from "react";
import {
  type CustomerOrder,
  type OrderViolation,
  type ReturnRequest,
  type ReturnRequestKind,
  type ReturnRequestSubmitter,
  submitReturnRequest,
} from "@/api/client";
import { CLOSE_BUTTON, CLOSE_ICON } from "@/components/close-button";
import { BLOCKED_FIELD, blockedRadio, RADIO, RADIO_CARD } from "@/components/LockableFields";
import { QuantityBox } from "@/components/QuantityBox";
import { Panel, PanelTitle } from "@/components/ScreenLayout";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { cn } from "@/lib/utils";
import { formatOrderMoment } from "./order-format";

export const KIND_LABELS: Record<ReturnRequestKind, string> = { withdrawal: "Zwrot", complaint: "Reklamacja" };

const KIND_HINTS: Record<ReturnRequestKind, string> = {
  withdrawal: "Odstąpienie od umowy bez podania przyczyny",
  complaint: "Wada, uszkodzenie albo niezgodność z opisem",
};

type Reason = NonNullable<ReturnRequest["reason"]>;

/** The reasons of each kind (docs/features/post-sale/spec.md, „Zgłoszenie”), in the order of the list. */
const REASONS: Record<ReturnRequestKind, [Reason, string][]> = {
  withdrawal: [
    ["changed_mind", "Rezygnuję z zakupu"],
    ["wrong_size", "Nie pasuje rozmiar"],
    ["not_as_expected", "Produkt nie spełnia oczekiwań"],
    ["other", "Inny powód"],
  ],
  complaint: [
    ["damaged", "Produkt uszkodzony"],
    ["defective", "Produkt wadliwy"],
    ["not_as_described", "Niezgodny z opisem"],
    ["wrong_item", "Otrzymano inny produkt"],
    ["other", "Inny powód"],
  ],
};

const REASON_LABELS = Object.fromEntries([...REASONS.withdrawal, ...REASONS.complaint]) as Record<Reason, string>;

const STATUS_LABELS: Record<ReturnRequest["status"], string> = { submitted: "Zgłoszone", accepted: "Przyjęte", rejected: "Odrzucone" };
const STATUS_BADGES = { submitted: "fade-primary", accepted: "fade-success", rejected: "fade-dark" } as const satisfies Record<ReturnRequest["status"], string>;

const SUBMIT_FAILED = "Nie udało się wysłać zgłoszenia. Spróbuj ponownie.";
const RATE_LIMITED = "Wysłano zbyt wiele zgłoszeń. Spróbuj ponownie później.";
const NOT_FOUND = "Nie znaleźliśmy zamówienia.";

const warsawDay = new Intl.DateTimeFormat("pl-PL", { timeZone: "Europe/Warsaw", day: "numeric", month: "long", year: "numeric" });
/** A day of the API (`2026-11-26`, a day of Europe/Warsaw) as „26 listopada 2026”. */
const formatDay = (day: string) => {
  const noon = new Date(`${day}T12:00:00Z`);
  return Number.isNaN(noon.getTime()) ? day : warsawDay.format(noon);
};

const HEAD = "border-b border-border px-3 pb-3.5 text-label font-semibold tracking-[0.08em] whitespace-nowrap text-muted-foreground uppercase first:pl-0 last:pr-0";
const CELL =
  "px-3 py-[1.125rem] align-top first:pl-0 last:pr-0 max-md:flex max-md:items-start max-md:justify-between max-md:gap-4 max-md:px-0 max-md:py-[0.3125rem] max-md:text-right max-md:before:shrink-0 max-md:before:text-xs max-md:before:text-muted-foreground max-md:before:content-[attr(data-title)]";

const ID = "return-request";
const NOTICE_ID = `${ID}-notice`;

type Notice = { kind: "success" | "error"; text: string };

/**
 * The return and complaint requests of an order (docs/features/post-sale/spec.md), for the account and for the status
 * page of a guest: the last days of both kinds, the requests with their pieces, status and the reason of a rejection,
 * and the button of a new request while the API gives a kind that may be submitted and pieces free to request. All of it
 * is what the API gives; the page decides nothing. After a submission the parent reads the order again (`onSubmitted`).
 */
export function OrderReturnRequests({
  order,
  submitter,
  onSubmitted,
  onSignedOut,
}: {
  order: CustomerOrder;
  submitter: ReturnRequestSubmitter;
  onSubmitted: () => Promise<void>;
  onSignedOut?: () => void;
}) {
  const [open, setOpen] = useState(false);
  const [notice, setNotice] = useState<Notice | null>(null);
  const noticeRef = useRef<HTMLDivElement>(null);
  const opener = useRef<HTMLButtonElement>(null);
  const focusNotice = useRef(false);
  const requestWindow = order.returnRequestWindow;
  const lines = order.lines.filter((line) => line.requestableQuantity > 0);
  const kinds = requestWindow?.kinds ?? [];
  const canRequest = kinds.length > 0 && lines.length > 0;
  const names = new Map(order.lines.map((line) => [line.variantId, line]));

  useEffect(() => {
    if (focusNotice.current && notice) {
      focusNotice.current = false;
      noticeRef.current?.focus();
    }
  }, [notice]);

  async function submitted(request: ReturnRequest) {
    focusNotice.current = true;
    setNotice({ kind: "success", text: `Przyjęliśmy zgłoszenie ${request.number}. Potwierdzenie wyślemy e-mailem.` });
    setOpen(false);
    await onSubmitted();
  }

  return (
    <Panel as="section" aria-labelledby={`${ID}s-title`} className="flex flex-col gap-5">
      <div className="flex flex-wrap items-start justify-between gap-x-6 gap-y-4">
        <div className="flex flex-col gap-1.5">
          <PanelTitle id={`${ID}s-title`}>Zwroty i reklamacje</PanelTitle>
          {requestWindow === null ? (
            <p className="text-sm text-muted-foreground">Zwrot albo reklamację zgłosisz po dostarczeniu zamówienia.</p>
          ) : (
            <p data-testid="return-request-window" className="text-sm text-muted-foreground">
              Zwrot do {formatDay(requestWindow.withdrawalUntil)} · Reklamacja do {formatDay(requestWindow.complaintUntil)}
            </p>
          )}
        </div>
        {canRequest ? (
          <Button
            ref={opener}
            type="button"
            onClick={() => {
              setNotice(null);
              setOpen(true);
            }}
          >
            <Undo2Icon aria-hidden />
            Zgłoś zwrot lub reklamację
          </Button>
        ) : null}
      </div>

      <div aria-live="polite" className="contents">
        {notice ? (
          <Alert ref={noticeRef} tabIndex={-1} id={NOTICE_ID} role={notice.kind === "error" ? "alert" : "status"} variant={notice.kind === "error" ? "destructive" : "default"}>
            <AlertDescription>{notice.text}</AlertDescription>
          </Alert>
        ) : null}
      </div>

      {order.returnRequests.length === 0 ? (
        <p className="text-muted-foreground">To zamówienie nie ma zgłoszeń.</p>
      ) : (
        <table role="table" aria-label="Zgłoszenia zamówienia" className="w-full border-collapse text-left text-ui">
          <thead role="rowgroup" className="max-md:hidden">
            <tr role="row">
              {["Zgłoszenie", "Rodzaj", "Produkty", "Status"].map((head) => (
                <th key={head} role="columnheader" scope="col" className={HEAD}>
                  {head}
                </th>
              ))}
            </tr>
          </thead>
          <tbody role="rowgroup">
            {[...order.returnRequests].reverse().map((request) => (
              <tr key={request.id} role="row" data-testid="return-request" className="border-b border-border last:border-b-0 max-md:block max-md:py-3.5">
                <td role="cell" data-title="Zgłoszenie" className={CELL}>
                  <span className="flex flex-col max-md:items-end">
                    <strong className="font-semibold">{request.number}</strong>
                    <span className="text-sm text-muted-foreground">{formatOrderMoment(request.submittedAt)}</span>
                  </span>
                </td>
                <td role="cell" data-title="Rodzaj" className={CELL}>
                  <span className="flex flex-col max-md:items-end">
                    <span className="font-semibold">{KIND_LABELS[request.kind]}</span>
                    {request.reason === null ? null : <span className="text-sm text-muted-foreground">{REASON_LABELS[request.reason]}</span>}
                  </span>
                </td>
                <td role="cell" data-title="Produkty" className={CELL}>
                  <ul className="flex min-w-0 flex-col gap-1 max-md:items-end">
                    {request.lines.map((line) => {
                      const ordered = names.get(line.variantId);
                      return (
                        <li key={line.variantId} className="wrap-anywhere">
                          {ordered ? ordered.productName : "Produkt"}
                          {ordered && ordered.variantLabel !== "" ? <span className="text-muted-foreground">, {ordered.variantLabel}</span> : null}{" "}
                          <span className="whitespace-nowrap text-muted-foreground tabular-nums">× {line.quantity}</span>
                        </li>
                      );
                    })}
                  </ul>
                </td>
                <td role="cell" data-title="Status" className={CELL}>
                  <span className="flex flex-col items-end gap-1.5 md:items-start">
                    <Badge variant={STATUS_BADGES[request.status]} data-testid="return-request-status">
                      {STATUS_LABELS[request.status]}
                    </Badge>
                    {request.decidedAt === null ? null : <span className="text-sm text-muted-foreground">{formatOrderMoment(request.decidedAt)}</span>}
                    {request.rejectionReason === null ? null : (
                      <span data-testid="return-request-rejection" className="max-w-64 text-sm wrap-anywhere">
                        Powód: {request.rejectionReason}
                      </span>
                    )}
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {canRequest && requestWindow ? (
        <ReturnRequestDialog
          open={open}
          onOpenChange={setOpen}
          order={order}
          kinds={kinds}
          until={{ withdrawal: requestWindow.withdrawalUntil, complaint: requestWindow.complaintUntil }}
          lines={lines}
          submitter={submitter}
          onSubmitted={submitted}
          onSignedOut={onSignedOut}
          opener={opener}
          notice={noticeRef}
          onGone={async (text) => {
            focusNotice.current = true;
            setNotice({ kind: "error", text });
            setOpen(false);
            await onSubmitted();
          }}
        />
      ) : null}
    </Panel>
  );
}

type Line = CustomerOrder["lines"][number];
type Field = "kind" | "reason" | "description" | "lines" | `line:${string}`;

const fieldId = (field: Field) => `${ID}-${field.replace(":", "-")}`;

/** The field of the form a violation of the API belongs to (`lines[0].quantity` is the line sent first). */
function fieldOf(violation: OrderViolation, sent: { variantId: string }[]): Field | null {
  const path = violation.propertyPath;
  if (path === "kind" || path === "reason" || path === "description" || path === "lines") return path;
  const index = /^lines\[(\d+)\]/.exec(path)?.[1];
  const line = index === undefined ? undefined : sent[Number(index)];
  return line ? `line:${line.variantId}` : null;
}

/**
 * The form of a new request in the template's modal (`.modal.modal--lg`: header, body, footer). The key of the
 * submission is new for every content: a retry of the same content after a failure goes with the same key (the API
 * answers the stored request), a changed content with another. The fields stay focusable and change nothing while the
 * request runs (the one lock of the forms, `LockableFields`), and the dialog does not close then. After a 422 the focus
 * goes to the first field with an error, after another refusal to the message at the top of the form.
 */
function ReturnRequestDialog({
  open,
  onOpenChange,
  order,
  kinds,
  until,
  lines,
  submitter,
  onSubmitted,
  onSignedOut,
  opener,
  notice,
  onGone,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  order: CustomerOrder;
  kinds: ReturnRequestKind[];
  until: Record<ReturnRequestKind, string>;
  lines: Line[];
  submitter: ReturnRequestSubmitter;
  onSubmitted: (request: ReturnRequest) => Promise<void>;
  onSignedOut?: () => void;
  /** True when the page moves the focus itself once the dialog closes (to its message). */
  opener: RefObject<HTMLButtonElement | null>;
  notice: RefObject<HTMLDivElement | null>;
  onGone: (text: string) => Promise<void>;
}) {
  const [kind, setKind] = useState<ReturnRequestKind>(kinds[0]);
  const [reason, setReason] = useState<Reason | "">("");
  const [description, setDescription] = useState("");
  const [quantities, setQuantities] = useState<Record<string, number>>({});
  const [errors, setErrors] = useState<Partial<Record<Field, string>>>({});
  const [failure, setFailure] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [key, setKey] = useState(() => crypto.randomUUID());
  const running = useRef(false);
  const focusTarget = useRef<string | null>(null);

  // A new form at every opening.
  const [shownFor, setShownFor] = useState(open);
  if (shownFor !== open) {
    setShownFor(open);
    if (open) {
      setKind(kinds[0]);
      setReason("");
      setDescription("");
      setQuantities({});
      setErrors({});
      setFailure(null);
      setKey(crypto.randomUUID());
    }
  }

  useEffect(() => {
    if (focusTarget.current === null) return;
    document.getElementById(focusTarget.current)?.focus();
    focusTarget.current = null;
  });

  /** A change of the content: its error goes, and the next submission is another one (a new key). */
  function changed(field: Field) {
    setErrors((current) => {
      const next = { ...current };
      delete next[field];
      if (field.startsWith("line:")) delete next.lines;
      return next;
    });
    setKey(crypto.randomUUID());
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (running.current) return;
    running.current = true;
    setBusy(true);
    setFailure(null);
    const sent = lines.filter((line) => (quantities[line.variantId] ?? 0) > 0).map((line) => ({ variantId: line.variantId, quantity: quantities[line.variantId] }));
    void submitReturnRequest(
      submitter,
      { kind, reason: reason === "" ? null : reason, description: description.trim() === "" ? null : description, lines: sent },
      key,
    )
      .then(async (result) => {
        switch (result.status) {
          case "ok":
            setErrors({});
            await onSubmitted(result.data);
            return;
          case "invalid": {
            const fieldErrors: Partial<Record<Field, string>> = {};
            const others: string[] = [];
            for (const violation of result.violations) {
              const field = fieldOf(violation, sent);
              if (field) fieldErrors[field] ??= violation.title;
              else others.push(violation.title);
            }
            setErrors(fieldErrors);
            const shown: Field[] = ["kind", "reason", ...lines.map((line) => `line:${line.variantId}` as Field), "lines", "description"];
            const first = shown.find((field) => fieldErrors[field]);
            if (first) {
              focusTarget.current = first === "lines" ? fieldId(`line:${lines[0].variantId}`) : fieldId(first);
            } else {
              setFailure(result.detail ?? others[0] ?? SUBMIT_FAILED);
              focusTarget.current = `${ID}-failure`;
            }
            if (others.length > 0 && first) setFailure(others.join(" "));
            return;
          }
          case "conflict":
            if (result.windowClosed) {
              await onGone(result.detail ?? SUBMIT_FAILED);
              return;
            }
            // The key was used by other content: a new key makes the next submission another one.
            setKey(crypto.randomUUID());
            setFailure(SUBMIT_FAILED);
            break;
          case "not_found":
            await onGone(result.detail ?? NOT_FOUND);
            return;
          case "unauthorized":
            onSignedOut?.();
            return;
          case "rate_limited":
            setFailure(result.detail ?? RATE_LIMITED);
            break;
          case "failed":
            setFailure(SUBMIT_FAILED);
            break;
        }
        focusTarget.current = `${ID}-failure`;
      })
      .finally(() => {
        running.current = false;
        setBusy(false);
      });
  }

  const error = (field: Field) =>
    errors[field] ? (
      <p id={`${fieldId(field)}-error`} className="mt-1.5 text-sm text-destructive">
        {errors[field]}
      </p>
    ) : null;

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!busy) onOpenChange(next);
      }}
    >
      <DialogContent
        showCloseButton={false}
        onCloseAutoFocus={(event) => {
          // The dialog has no Radix trigger: the focus goes back to the button that opened it, unless a notice of the
          // outcome took it.
          event.preventDefault();
          if (notice.current === null || notice.current !== document.activeElement) opener.current?.focus();
        }}
        aria-describedby={`${ID}-dialog-description`}
        overlayClassName="bg-backdrop backdrop-blur-sm backdrop-saturate-[1.15] duration-500"
        className="flex max-h-[90dvh] w-[min(92vw,48rem)] max-w-none flex-col gap-0 overflow-hidden rounded-xl border-0 bg-background p-0 shadow-modal duration-500 ease-out data-[state=open]:slide-in-from-bottom-3 data-[state=closed]:slide-out-to-bottom-3 data-[state=open]:zoom-in-96 data-[state=closed]:zoom-out-96 sm:max-w-none"
      >
        <form noValidate onSubmit={submit} aria-busy={busy || undefined} className="flex min-h-0 flex-1 flex-col">
          <div className="flex shrink-0 items-center justify-between gap-4 border-b border-border-soft py-[1.125rem] pr-5 pl-6 sm:pl-7">
            <div className="flex min-w-0 flex-col gap-0.5">
              <DialogTitle className="text-lg font-semibold tracking-[-0.015em] text-balance">Zgłoś zwrot lub reklamację</DialogTitle>
              <DialogDescription id={`${ID}-dialog-description`}>Zamówienie {order.number}</DialogDescription>
            </div>
            <DialogClose asChild>
              <button type="button" aria-disabled={busy || undefined} className={CLOSE_BUTTON}>
                <XIcon aria-hidden className={CLOSE_ICON} />
                <span className="sr-only">Zamknij</span>
              </button>
            </DialogClose>
          </div>

          <div className="flex min-h-0 flex-1 flex-col gap-6 overflow-y-auto px-6 py-6 sm:px-7">
            <div aria-live="assertive" className="contents">
              {failure ? (
                <Alert id={`${ID}-failure`} tabIndex={-1} role="alert" variant="destructive">
                  <AlertDescription>{failure}</AlertDescription>
                </Alert>
              ) : null}
            </div>

            <fieldset className="flex flex-col gap-2.5" aria-describedby={errors.kind ? `${fieldId("kind")}-error` : undefined}>
              <legend className="mb-2.5 text-sm font-medium">Rodzaj zgłoszenia</legend>
              <div className="grid gap-3 sm:grid-cols-2">
                {kinds.map((option, index) => (
                  <label key={option} className={cn(RADIO_CARD, "items-start", busy && "cursor-not-allowed")}>
                    <input
                      id={index === 0 ? fieldId("kind") : undefined}
                      type="radio"
                      name="kind"
                      value={option}
                      checked={kind === option}
                      className={cn(RADIO, "mt-0.5")}
                      {...blockedRadio(busy)}
                      onChange={() => {
                        if (busy) return;
                        setKind(option);
                        setReason("");
                        // The rules of the reason and the description are another kind's: their errors go too.
                        setErrors((current) => {
                          const next = { ...current };
                          delete next.reason;
                          delete next.description;
                          return next;
                        });
                        changed("kind");
                      }}
                    />
                    <span className="flex min-w-0 flex-col">
                      <span className="font-semibold tracking-[-0.01em]">{KIND_LABELS[option]}</span>
                      <span className="text-sm text-muted-foreground">{KIND_HINTS[option]}</span>
                      <span className="mt-1 text-sm text-muted-foreground">Do {formatDay(until[option])}</span>
                    </span>
                  </label>
                ))}
              </div>
              {error("kind")}
            </fieldset>

            <div className="flex flex-col gap-1.5">
              <label htmlFor={fieldId("reason")} className="text-sm font-medium">
                Powód{kind === "withdrawal" ? <span className="font-normal text-muted-foreground"> (opcjonalnie)</span> : null}
              </label>
              <div className="relative">
                <select
                  id={fieldId("reason")}
                  value={reason}
                  aria-disabled={busy || undefined}
                  aria-invalid={errors.reason ? true : undefined}
                  aria-describedby={errors.reason ? `${fieldId("reason")}-error` : undefined}
                  onChange={(event) => {
                    if (busy) return;
                    setReason(event.target.value as Reason | "");
                    changed("reason");
                  }}
                  className={cn(
                    "h-11 w-full appearance-none rounded-md border border-input bg-background py-2 pr-10 pl-3.5 text-base text-foreground transition-colors hover:border-foreground aria-invalid:border-2 aria-invalid:border-destructive md:text-ui",
                    BLOCKED_FIELD,
                  )}
                >
                  <option value="">{kind === "withdrawal" ? "Nie podaję powodu" : "Wybierz powód"}</option>
                  {REASONS[kind].map(([value, label]) => (
                    <option key={value} value={value}>
                      {label}
                    </option>
                  ))}
                </select>
                <ChevronDownIcon aria-hidden className="pointer-events-none absolute top-1/2 right-3.5 size-4 -translate-y-1/2 text-soft-foreground" />
              </div>
              {error("reason")}
            </div>

            <fieldset className="flex flex-col">
              <legend className="mb-1 text-sm font-medium">Produkty</legend>
              <p id={`${ID}-lines-hint`} className="text-sm text-muted-foreground">
                Wybierz liczbę sztuk każdego produktu, który chcesz zgłosić.
              </p>
              <ul className="mt-2 flex flex-col">
                {lines.map((line) => {
                  const field: Field = `line:${line.variantId}`;
                  const name = line.variantLabel === "" ? line.productName : `${line.productName}, ${line.variantLabel}`;
                  return (
                    <li key={line.variantId} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-border py-3.5 last:border-b-0">
                      <span className="flex min-w-0 flex-1 flex-col">
                        <span className="leading-[1.35] font-semibold wrap-anywhere">{line.productName}</span>
                        {line.variantLabel === "" ? null : <span className="text-sm text-muted-foreground wrap-anywhere">{line.variantLabel}</span>}
                        <span className="text-sm text-muted-foreground">Możesz zgłosić: {line.requestableQuantity} szt.</span>
                        {error(field)}
                      </span>
                      <LineQuantity
                        id={fieldId(field)}
                        name={name}
                        value={quantities[line.variantId] ?? 0}
                        max={line.requestableQuantity}
                        locked={busy}
                        invalid={Boolean(errors[field] ?? errors.lines)}
                        describedBy={errors[field] ? `${fieldId(field)}-error` : errors.lines ? `${fieldId("lines")}-error` : `${ID}-lines-hint`}
                        onChange={(value) => {
                          setQuantities((current) => ({ ...current, [line.variantId]: value }));
                          changed(field);
                        }}
                      />
                    </li>
                  );
                })}
              </ul>
              {error("lines")}
            </fieldset>

            <div className="flex flex-col gap-1.5">
              <label htmlFor={fieldId("description")} className="text-sm font-medium">
                Opis{kind === "withdrawal" ? <span className="font-normal text-muted-foreground"> (opcjonalnie)</span> : null}
              </label>
              <textarea
                id={fieldId("description")}
                value={description}
                rows={4}
                readOnly={busy}
                aria-disabled={busy || undefined}
                aria-invalid={errors.description ? true : undefined}
                aria-describedby={`${fieldId("description")}-hint${errors.description ? ` ${fieldId("description")}-error` : ""}`}
                onChange={(event) => {
                  if (busy) return;
                  setDescription(event.target.value);
                  changed("description");
                }}
                className={cn(
                  "min-h-28 w-full rounded-md border border-input bg-background px-3.5 py-2.5 text-base text-foreground transition-colors placeholder:text-muted-foreground hover:border-foreground aria-invalid:border-2 aria-invalid:border-destructive md:text-ui",
                  BLOCKED_FIELD,
                )}
              />
              <p id={`${fieldId("description")}-hint`} className="text-sm text-muted-foreground">
                {kind === "complaint" ? "Opisz wadę albo uszkodzenie, co najmniej 10 znaków. " : ""}Do 2000 znaków.
              </p>
              {error("description")}
            </div>
          </div>

          <div className="flex shrink-0 flex-col-reverse gap-3 border-t border-border-soft px-6 pt-4 pb-6 sm:flex-row sm:flex-wrap sm:items-center sm:justify-end sm:px-7 max-sm:*:w-full">
            <DialogClose asChild>
              <Button type="button" variant="outline" aria-disabled={busy || undefined}>
                Anuluj
              </Button>
            </DialogClose>
            <Button type="submit" aria-disabled={busy || undefined}>
              {busy ? "Wysyłanie…" : "Wyślij zgłoszenie"}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}

/**
 * The number of pieces of a line, from 0 to `max`, in the quantity box of the template. The steppers change it at once;
 * a typed number counts when the field loses the focus or on Enter, brought into the bounds (text that is no whole
 * number brings back the last value).
 */
function LineQuantity({
  id,
  name,
  value,
  max,
  locked,
  invalid,
  describedBy,
  onChange,
}: {
  id: string;
  name: string;
  value: number;
  max: number;
  locked: boolean;
  invalid: boolean;
  describedBy: string;
  onChange: (value: number) => void;
}) {
  const [draft, setDraft] = useState(String(value));
  const [shown, setShown] = useState(value);
  if (shown !== value) {
    setShown(value);
    setDraft(String(value));
  }

  function commit() {
    const typed = Number(draft);
    const next = draft.trim() !== "" && Number.isInteger(typed) ? Math.min(max, Math.max(0, typed)) : value;
    setDraft(String(next));
    if (next !== value) onChange(next);
  }

  return (
    <QuantityBox
      id={id}
      name={name}
      locked={locked}
      invalid={invalid}
      minusInactive={value <= 0}
      plusInactive={value >= max}
      onStep={(by) => onChange(value + by)}
      min={0}
      max={max}
      aria-describedby={describedBy}
      value={draft}
      onChange={(event) => {
        if (!locked) setDraft(event.target.value);
      }}
      onBlur={commit}
      onKeyDown={(event) => {
        if (event.key === "Enter") {
          event.preventDefault();
          commit();
        }
      }}
    />
  );
}
