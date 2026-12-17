import { Minus, Plus } from "lucide-react";
import type { InputHTMLAttributes } from "react";
import { cn } from "@/lib/utils";

const BOX =
  "inline-flex h-10 items-center rounded-full border-[1.5px] border-border bg-background p-1 transition-[border-color,box-shadow] focus-within:border-primary focus-within:ring-4 focus-within:ring-primary/15";
const STEP =
  "grid h-full w-8 place-items-center rounded-full text-soft-foreground transition-colors hover:bg-muted hover:text-foreground aria-disabled:cursor-not-allowed aria-disabled:bg-transparent aria-disabled:text-border";
const NUMBER =
  "h-full w-8 appearance-none bg-transparent p-0 text-center text-sm font-semibold tabular-nums text-foreground [appearance:textfield] aria-disabled:cursor-not-allowed aria-disabled:text-muted-foreground [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none";

/**
 * The small quantity box of the template (`.qty.qty--sm`): a pill with steppers around the number. The owner keeps
 * the typed text (`value`, `onChange`, `onBlur`) and decides what a step does (`onStep`). While `locked` the box keeps
 * the focus (`aria-disabled`, read-only) and its steppers do nothing.
 */
export function QuantityBox({
  name,
  locked,
  invalid,
  minusInactive,
  plusInactive,
  onStep,
  ...input
}: {
  name?: string;
  locked: boolean;
  invalid?: boolean;
  minusInactive: boolean;
  plusInactive: boolean;
  onStep: (by: 1 | -1) => void;
} & Omit<InputHTMLAttributes<HTMLInputElement>, "type" | "name" | "readOnly">) {
  const of = name ? `: ${name}` : "";
  return (
    <div className={cn(BOX, locked && "bg-muted", invalid && "border-destructive")}>
      <button
        type="button"
        aria-label={`Zmniejsz ilość${of}`}
        aria-disabled={locked || minusInactive || undefined}
        className={STEP}
        onClick={() => {
          if (!locked && !minusInactive) onStep(-1);
        }}
      >
        <Minus aria-hidden className="size-3.5" strokeWidth={1.75} />
      </button>
      <input
        type="number"
        inputMode="numeric"
        aria-label={`Ilość${of}`}
        aria-disabled={locked || undefined}
        aria-invalid={invalid || undefined}
        readOnly={locked}
        className={NUMBER}
        {...input}
      />
      <button
        type="button"
        aria-label={`Zwiększ ilość${of}`}
        aria-disabled={locked || plusInactive || undefined}
        className={STEP}
        onClick={() => {
          if (!locked && !plusInactive) onStep(1);
        }}
      >
        <Plus aria-hidden className="size-3.5" strokeWidth={1.75} />
      </button>
    </div>
  );
}
