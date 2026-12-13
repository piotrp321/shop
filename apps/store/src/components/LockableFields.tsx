import type { KeyboardEvent, MouseEvent } from "react";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";

// The one mechanism of the forms of the store that lock their fields while their own request runs (the checkout, the
// billing details of the account): `aria-disabled`, never `disabled`, which would drop the keyboard focus.

/** The look of a field blocked with `aria-disabled` (a button has its own in `Button`). */
export const BLOCKED_FIELD = "aria-disabled:cursor-not-allowed aria-disabled:border-border aria-disabled:bg-muted aria-disabled:text-muted-foreground";
export const BLOCKED_CHOICE = "cursor-not-allowed text-muted-foreground";

/** A radio as the template's `form-radio-card`: a bordered card, tinted with a ring while checked. */
export const RADIO_CARD =
  "flex min-h-11 cursor-pointer items-center gap-3 rounded-md border-[1.5px] border-border px-[1.125rem] py-4 text-ui font-normal transition-colors hover:border-chip-border hover:bg-soft has-checked:border-primary has-checked:bg-chip has-checked:ring-4 has-checked:ring-primary/10";
export const RADIO = "size-[1.125rem] shrink-0 accent-primary";

/** The keys that change the choice of a radio of a group: the arrows move it, Space chooses the focused one. */
const CHOICE_KEYS = new Set(["ArrowUp", "ArrowDown", "ArrowLeft", "ArrowRight", " "]);

/**
 * What a radio of a choice gets while the form is locked: `aria-disabled`, not `disabled` (which drops the focus), and
 * no change of the choice by a click, a tap, the arrows or Space. A cancelled click leaves the browser's choice as it
 * was; the handler of the change ignores it too.
 */
export function blockedRadio(locked: boolean) {
  if (!locked) return {};
  return {
    "aria-disabled": true,
    onClick: (event: MouseEvent<HTMLInputElement>) => event.preventDefault(),
    onKeyDown: (event: KeyboardEvent<HTMLInputElement>) => {
      if (CHOICE_KEYS.has(event.key)) event.preventDefault();
    },
  } as const;
}

/**
 * What a link out of a screen gets while the order of that screen is on its way (docs/features/kasa-fixes/spec.md, K2):
 * `aria-disabled` and no navigation, so the customer stays to see the result. The link keeps its focus and its place.
 */
export function blockedLink(locked: boolean): { "aria-disabled"?: true; className?: string; onClick?: (event: MouseEvent<HTMLAnchorElement>) => void } {
  if (!locked) return {};
  return {
    "aria-disabled": true,
    className: "cursor-not-allowed",
    onClick: (event) => event.preventDefault(),
  };
}

/** A labelled text field with its error, read-only with `aria-disabled` while the form is locked. */
export function TextField({
  id,
  name,
  label,
  type,
  autoComplete,
  value,
  error,
  locked,
  onChange,
}: {
  id: string;
  name: string;
  label: string;
  type: string;
  autoComplete: string;
  value: string;
  error?: string;
  locked: boolean;
  onChange: (value: string) => void;
}) {
  const errorId = `${id}-error`;
  return (
    <div className="flex flex-col gap-1.5">
      <Label htmlFor={id}>{label}</Label>
      <Input
        id={id}
        name={name}
        type={type}
        autoComplete={autoComplete}
        value={value}
        readOnly={locked}
        aria-disabled={locked ? true : undefined}
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? errorId : undefined}
        className={BLOCKED_FIELD}
        onChange={(event) => onChange(event.target.value)}
      />
      {error ? (
        <p id={errorId} className="text-sm text-destructive">
          {error}
        </p>
      ) : null}
    </div>
  );
}
