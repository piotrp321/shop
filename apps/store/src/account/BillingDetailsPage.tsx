"use client";

import { type FormEvent, useEffect, useRef, useState } from "react";
import { loadBillingDetails, removeBillingDetails, saveBillingDetails } from "@/api/client";
import { BillingFields, type BillingField, billingFieldId, billingFocusOrder, type BillingForm, billingFormOf, billingInputOf, emptyBillingForm, errorsAfterChange } from "@/checkout/BillingFields";
import { navigateTo } from "@/checkout/navigate";
import { ScreenMain } from "@/components/ScreenLayout";
import { BLOCKED_BUTTON } from "@/components/LockableFields";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { AccountTitle, LoadFailedAlert } from "./AccountScreen";
import { loginHref } from "./order-format";
import { SignedOut } from "./SignedOut";

export const BILLING_DETAILS_PATH = "/konto/dane-do-faktury";

const ID_PREFIX = "account-billing-";
const LOAD_FAILED = "Nie udało się wczytać danych do faktury. Spróbuj ponownie.";
const SAVE_FAILED = "Nie udało się zapisać danych do faktury. Spróbuj ponownie.";
const REMOVE_FAILED = "Nie udało się usunąć danych do faktury. Spróbuj ponownie.";

type Phase = "loading" | "ready" | "failed" | "signed_out";
/** What the last save or removal came to; the focus goes to it. */
type Notice = { kind: "success" | "error"; text: string };


/**
 * The remembered billing details of the signed-in customer (docs/features/invoicing/spec.md, F4): the details of the
 * last order with other billing details, changed or removed here, offered in the checkout. Loaded and saved in the
 * browser through the store's `/api/account/billing-details`; the form is locked while its request runs, and the
 * saved form is the one the API answers (trimmed, the NIP as digits).
 */
export function BillingDetailsPage() {
  const [phase, setPhase] = useState<Phase>("loading");
  const [attempt, setAttempt] = useState(0);
  const [billing, setBilling] = useState<BillingForm>(emptyBillingForm);
  const [saved, setSaved] = useState(false);
  const [errors, setErrors] = useState<Partial<Record<BillingField, string>>>({});
  const [notice, setNotice] = useState<Notice | null>(null);
  const [busy, setBusy] = useState(false);
  // Set with the state of an answer; the effect after its render moves the focus there.
  const focusTarget = useRef<string | null>(null);
  // A second click before the render of the lock sends nothing.
  const running = useRef(false);

  useEffect(() => {
    let active = true;
    void loadBillingDetails().then((result) => {
      if (!active) return;
      if (result.status === "ok") {
        setBilling(billingFormOf(result.data));
        setSaved(true);
        setPhase("ready");
      } else if (result.status === "not_found") {
        setPhase("ready");
      } else if (result.status === "unauthorized") {
        signOut();
      } else {
        setPhase("failed");
      }
    });
    return () => {
      active = false;
    };
  }, [attempt]);

  useEffect(() => {
    if (focusTarget.current === null) return;
    document.getElementById(focusTarget.current)?.focus();
    focusTarget.current = null;
  });

  function signOut() {
    navigateTo(loginHref(BILLING_DETAILS_PATH));
    setPhase("signed_out");
  }

  function show(next: Notice) {
    setNotice(next);
    focusTarget.current = `${ID_PREFIX}notice`;
  }

  function change(patch: Partial<BillingForm>) {
    if (busy) return;
    setBilling((current) => ({ ...current, ...patch }));
    setErrors((current) => errorsAfterChange(current, Object.keys(patch)));
  }

  async function run(request: () => Promise<void>) {
    if (running.current) return;
    running.current = true;
    setBusy(true);
    setNotice(null);
    try {
      await request();
    } finally {
      running.current = false;
      setBusy(false);
    }
  }

  function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    void run(async () => {
      const result = await saveBillingDetails(billingInputOf(billing));
      if (result.status === "ok") {
        setBilling(billingFormOf(result.data));
        setSaved(true);
        setErrors({});
        show({ kind: "success", text: "Zapisaliśmy dane do faktury." });
      } else if (result.status === "invalid") {
        const shown = billingFocusOrder(billing);
        const fieldErrors: Partial<Record<BillingField, string>> = {};
        for (const violation of result.violations) {
          const field = shown.find((candidate) => candidate === violation.propertyPath);
          if (field && fieldErrors[field] === undefined) fieldErrors[field] = violation.title;
        }
        setErrors(fieldErrors);
        const first = shown.find((field) => fieldErrors[field]);
        if (first) {
          focusTarget.current = billingFieldId(ID_PREFIX, first, billing.type);
        } else {
          show({ kind: "error", text: result.detail ?? result.violations[0]?.title ?? SAVE_FAILED });
        }
      } else if (result.status === "unauthorized") {
        signOut();
      } else {
        show({ kind: "error", text: SAVE_FAILED });
      }
    });
  }

  function remove() {
    void run(async () => {
      const result = await removeBillingDetails();
      if (result.status === "ok") {
        setBilling(emptyBillingForm);
        setSaved(false);
        setErrors({});
        show({ kind: "success", text: "Usunęliśmy dane do faktury." });
      } else if (result.status === "unauthorized") {
        signOut();
      } else {
        show({ kind: "error", text: REMOVE_FAILED });
      }
    });
  }

  return (
    <ScreenMain>
      <AccountTitle>Dane do faktury</AccountTitle>
      {phase === "loading" ? <p className="text-muted-foreground">Wczytywanie…</p> : null}
      {phase === "signed_out" ? <SignedOut returnTo={BILLING_DETAILS_PATH} /> : null}
      {phase === "failed" ? (
        <LoadFailedAlert
          message={LOAD_FAILED}
          onRetry={() => {
            setPhase("loading");
            setAttempt((current) => current + 1);
          }}
        />
      ) : null}
      {phase === "ready" ? (
        <>
          <p className="text-muted-foreground">
            Zapamiętujemy inne dane do faktury z Twojego ostatniego zamówienia i podpowiadamy je w kasie. Tutaj możesz je zmienić albo usunąć.
          </p>
          {saved ? null : <p className="text-lg">Nie masz zapamiętanych danych do faktury.</p>}
          <div aria-live="polite" className="contents">
            {notice ? (
              <Alert
                id={`${ID_PREFIX}notice`}
                tabIndex={-1}
                role={notice.kind === "error" ? "alert" : "status"}
                variant={notice.kind === "error" ? "destructive" : "default"}
              >
                <AlertDescription>{notice.text}</AlertDescription>
              </Alert>
            ) : null}
          </div>
          <form noValidate onSubmit={save} aria-busy={busy || undefined} className="flex flex-col gap-6">
            <BillingFields idPrefix={ID_PREFIX} billing={billing} errors={errors} locked={busy} onChange={change} />
            <div className="flex flex-wrap gap-3">
              <Button type="submit" className={BLOCKED_BUTTON} aria-disabled={busy || undefined}>
                Zapisz
              </Button>
              {saved ? (
                <Button type="button" variant="outline" className={BLOCKED_BUTTON} aria-disabled={busy || undefined} onClick={remove}>
                  Usuń dane
                </Button>
              ) : null}
            </div>
          </form>
        </>
      ) : null}
    </ScreenMain>
  );
}
