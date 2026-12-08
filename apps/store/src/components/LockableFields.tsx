import type { KeyboardEvent, MouseEvent } from "react";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";

// The one mechanism of the forms of the store that lock their fields while their own request runs (the checkout, the
// billing details of the account): `aria-disabled`, never `disabled`, which would drop the keyboard focus.

/** The look of a field or a button blocked with `aria-disabled`. */
export const BLOCKED_FIELD = "aria-disabled:cursor-not-allowed aria-disabled:border-border aria-disabled:bg-muted aria-disabled:text-muted-foreground";
export const BLOCKED_BUTTON = "aria-disabled:cursor-not-allowed aria-disabled:opacity-50";
export const BLOCKED_CHOICE = "cursor-not-allowed text-muted-foreground";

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
