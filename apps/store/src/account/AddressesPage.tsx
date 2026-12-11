"use client";

import { type FormEvent, useEffect, useLayoutEffect, useRef, useState } from "react";
import { type AddressBookResult, type AddressInput, loadAddresses, makeAddressDefault, type OrderViolation, removeAddress, saveAddress, type SavedAddress } from "@/api/client";
import { navigateTo } from "@/checkout/navigate";
import { TextField } from "@/components/LockableFields";
import { Panel } from "@/components/ScreenLayout";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { AccountTitle, LoadFailedAlert } from "./AccountScreen";
import { loginHref } from "./order-format";
import { SignedOut } from "./SignedOut";

export const ADDRESSES_PATH = "/konto/adresy";

const ID_PREFIX = "account-address-";
const NOTICE_ID = `${ID_PREFIX}notice`;
const LOAD_FAILED = "Nie udało się wczytać adresów. Spróbuj ponownie.";
const CHANGE_FAILED = "Nie udało się zapisać zmiany. Spróbuj ponownie.";

type Field = keyof AddressInput;
const FIELDS: { name: Field; label: string; autoComplete: string }[] = [
  { name: "fullName", label: "Imię i nazwisko", autoComplete: "name" },
  { name: "phone", label: "Telefon", autoComplete: "tel" },
  { name: "street", label: "Ulica i numer", autoComplete: "street-address" },
  { name: "postalCode", label: "Kod pocztowy", autoComplete: "postal-code" },
  { name: "city", label: "Miejscowość", autoComplete: "address-level2" },
];
const EMPTY: AddressInput = { fullName: "", phone: "", street: "", postalCode: "", city: "" };

type Phase = "loading" | "ready" | "failed" | "signed_out";
type Notice = { kind: "success" | "error"; text: string };
/** The address being edited: `null` id for a new one. */
type Editing = { id: string | null; form: AddressInput };

/**
 * The saved addresses of the signed-in customer (docs/features/checkout-delivery/spec.md, D2): the list with the
 * default first, adding, changing, removing and choosing the default. Each change answers the whole book, which is shown
 * as the API gives it; one request at a time, the page locked while it runs.
 */
export function AddressesPage() {
  const [phase, setPhase] = useState<Phase>("loading");
  const [attempt, setAttempt] = useState(0);
  const [items, setItems] = useState<SavedAddress[]>([]);
  const [editing, setEditing] = useState<Editing | null>(null);
  const [errors, setErrors] = useState<Partial<Record<Field, string>>>({});
  const [notice, setNotice] = useState<Notice | null>(null);
  const [busy, setBusy] = useState(false);
  const focusTarget = useRef<string | null>(null);
  const running = useRef(false);

  function signOut() {
    navigateTo(loginHref(ADDRESSES_PATH));
    setPhase("signed_out");
  }

  useEffect(() => {
    let active = true;
    void loadAddresses().then((result) => {
      if (!active) return;
      if (result.status === "ok") {
        setItems(result.data.items);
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

  useLayoutEffect(() => {
    if (focusTarget.current === null) return;
    document.getElementById(focusTarget.current)?.focus();
    focusTarget.current = null;
  });

  function show(next: Notice) {
    setNotice(next);
    focusTarget.current = NOTICE_ID;
  }

  function startEditing(address: SavedAddress | null) {
    if (busy) return;
    const { fullName, phone, street, postalCode, city } = address ?? EMPTY;
    setEditing({ id: address?.id ?? null, form: { fullName, phone, street, postalCode, city } });
    setErrors({});
    setNotice(null);
    focusTarget.current = `${ID_PREFIX}fullName`;
  }

  function change(name: Field, value: string) {
    if (busy || editing === null) return;
    setEditing({ ...editing, form: { ...editing.form, [name]: value } });
    setErrors((current) => ({ ...current, [name]: undefined }));
  }

  /** Runs one change of the book and shows its answer; `success` is the message of a change that went through. */
  async function run(request: () => Promise<AddressBookResult>, success: string, onInvalid?: (violations: OrderViolation[]) => boolean) {
    if (running.current) return;
    running.current = true;
    setBusy(true);
    setNotice(null);
    try {
      const result = await request();
      if (result.status === "ok") {
        setItems(result.data.items);
        setEditing(null);
        setErrors({});
        show({ kind: "success", text: success });
      } else if (result.status === "unauthorized") {
        signOut();
      } else if (result.status === "failed") {
        show({ kind: "error", text: CHANGE_FAILED });
      } else {
        // Messages of the fields are shown at them.
        if (result.status === "invalid" && onInvalid?.(result.violations)) return;
        show({ kind: "error", text: result.detail ?? result.violations[0]?.title ?? CHANGE_FAILED });
      }
    } finally {
      running.current = false;
      setBusy(false);
    }
  }

  function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (editing === null) return;
    const { id, form } = editing;
    void run(() => saveAddress(id, form), id === null ? "Dodaliśmy adres." : "Zapisaliśmy adres.", (violations) => {
      const fieldErrors: Partial<Record<Field, string>> = {};
      for (const violation of violations) {
        const field = FIELDS.find((candidate) => candidate.name === violation.propertyPath)?.name;
        if (field && fieldErrors[field] === undefined) fieldErrors[field] = violation.title;
      }
      const first = FIELDS.find((field) => fieldErrors[field.name]);
      if (first === undefined) return false;
      setErrors(fieldErrors);
      focusTarget.current = `${ID_PREFIX}${first.name}`;
      return true;
    });
  }

  return (
    <>
      <AccountTitle>Adresy</AccountTitle>
      {phase === "loading" ? <p className="text-muted-foreground">Wczytywanie…</p> : null}
      {phase === "signed_out" ? <SignedOut returnTo={ADDRESSES_PATH} /> : null}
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
        <Panel className="flex flex-col gap-6" aria-busy={busy || undefined}>
          <p className="text-muted-foreground">Zapisane adresy podpowiadamy w kasie. Adres domyślny wybieramy od razu.</p>
          <div aria-live="polite" className="contents">
            {notice ? (
              <Alert id={NOTICE_ID} tabIndex={-1} role={notice.kind === "error" ? "alert" : "status"} variant={notice.kind === "error" ? "destructive" : "default"}>
                <AlertDescription>{notice.text}</AlertDescription>
              </Alert>
            ) : null}
          </div>
          {items.length === 0 ? <p className="text-lg">Nie masz zapisanych adresów.</p> : null}
          {items.length > 0 ? (
            <ul className="grid gap-4 sm:grid-cols-2">
              {items.map((address) => (
                <li key={address.id} className="flex flex-col gap-3 rounded-lg border border-border p-4">
                  <address className="not-italic wrap-anywhere">
                    <span className="font-semibold">{address.fullName}</span>
                    {address.isDefault ? <span className="ml-2 rounded-full bg-chip px-2 py-0.5 text-xs font-semibold text-chip-foreground">Domyślny</span> : null}
                    <br />
                    {address.street}
                    <br />
                    {address.postalCode} {address.city}
                    <br />
                    {address.phone}
                  </address>
                  {/* „Ustaw jako domyślny” last: on a narrow card it wraps alone, under „Zmień” and „Usuń”. */}
                  <div className="mt-auto flex flex-wrap gap-2">
                    <Button type="button" size="sm" variant="outline" aria-disabled={busy || undefined} onClick={() => startEditing(address)}>
                      Zmień<span className="sr-only"> adres {address.street}</span>
                    </Button>
                    <Button type="button" size="sm" variant="outline" aria-disabled={busy || undefined} onClick={() => void run(() => removeAddress(address.id), "Usunęliśmy adres.")}>
                      Usuń<span className="sr-only"> adres {address.street}</span>
                    </Button>
                    {address.isDefault ? null : (
                      <Button type="button" size="sm" variant="outline" aria-disabled={busy || undefined} onClick={() => void run(() => makeAddressDefault(address.id), "Ustawiliśmy adres domyślny.")}>
                        Ustaw jako domyślny<span className="sr-only"> adres {address.street}</span>
                      </Button>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          ) : null}
          {editing === null ? (
            <div>
              <Button type="button" aria-disabled={busy || undefined} onClick={() => startEditing(null)}>
                Dodaj adres
              </Button>
            </div>
          ) : (
            <form noValidate onSubmit={save} aria-busy={busy || undefined} aria-labelledby={`${ID_PREFIX}form-title`} className="flex flex-col gap-5">
              <h3 id={`${ID_PREFIX}form-title`} className="text-lg font-semibold">
                {editing.id === null ? "Nowy adres" : "Zmiana adresu"}
              </h3>
              <div className="grid gap-x-4 gap-y-5 sm:grid-cols-2">
                {FIELDS.map((field) => (
                  <TextField
                    key={field.name}
                    id={`${ID_PREFIX}${field.name}`}
                    name={field.name}
                    label={field.label}
                    type={field.name === "phone" ? "tel" : "text"}
                    autoComplete={field.autoComplete}
                    value={editing.form[field.name]}
                    error={errors[field.name]}
                    locked={busy}
                    onChange={(value) => change(field.name, value)}
                  />
                ))}
              </div>
              <div className="flex flex-wrap gap-3">
                <Button type="submit" aria-disabled={busy || undefined}>
                  Zapisz adres
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  aria-disabled={busy || undefined}
                  onClick={() => {
                    if (busy) return;
                    setEditing(null);
                    setErrors({});
                  }}
                >
                  Anuluj
                </Button>
              </div>
            </form>
          )}
        </Panel>
      ) : null}
    </>
  );
}
