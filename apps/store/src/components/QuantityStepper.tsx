import { Minus, Plus } from "lucide-react";
import { cn } from "@/lib/utils";

/** The small quantity box of the template (`.qty.qty--sm`): a pill with steppers around the number. */
export const STEPPER_BOX =
  "inline-flex h-10 items-center rounded-full border-[1.5px] border-border bg-background p-1 transition-[border-color,box-shadow] focus-within:border-primary focus-within:ring-4 focus-within:ring-primary/15";
/** A stepper of the box (`.qty-btn`). */
export const STEPPER_BUTTON =
  "grid h-full w-8 place-items-center rounded-full text-soft-foreground transition-colors hover:bg-muted hover:text-foreground aria-disabled:cursor-not-allowed aria-disabled:bg-transparent aria-disabled:text-border";
/** The number of the box (`.qty-input`). */
export const STEPPER_INPUT =
  "w-8 appearance-none bg-transparent p-0 text-center text-sm font-semibold tabular-nums text-foreground [appearance:textfield] aria-disabled:cursor-not-allowed aria-disabled:text-muted-foreground [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none";

/**
 * A whole number from `min` to `max` in the quantity box of the template, changed by its steppers or typed. A typed
 * value outside the bounds goes back to the bounds when the field loses the focus. While `locked` the box keeps the
 * focus (`aria-disabled`, read-only) and changes nothing.
 */
export function QuantityStepper({
  id,
  name,
  value,
  min,
  max,
  locked,
  invalid,
  describedBy,
  onChange,
}: {
  id: string;
  name: string;
  value: number;
  min: number;
  max: number;
  locked: boolean;
  invalid?: boolean;
  describedBy?: string;
  onChange: (value: number) => void;
}) {
  const clamp = (next: number) => Math.min(max, Math.max(min, next));
  const minusInactive = locked || value <= min;
  const plusInactive = locked || value >= max;
  return (
    <div className={cn(STEPPER_BOX, locked && "bg-muted", invalid && "border-destructive")}>
      <button
        type="button"
        aria-label={`Zmniejsz ilość: ${name}`}
        aria-disabled={minusInactive || undefined}
        className={STEPPER_BUTTON}
        onClick={() => {
          if (!minusInactive) onChange(value - 1);
        }}
      >
        <Minus aria-hidden className="size-3.5" strokeWidth={1.75} />
      </button>
      <input
        id={id}
        type="number"
        inputMode="numeric"
        min={min}
        max={max}
        aria-label={`Ilość: ${name}`}
        aria-disabled={locked || undefined}
        aria-invalid={invalid || undefined}
        aria-describedby={describedBy}
        readOnly={locked}
        className={STEPPER_INPUT}
        value={value}
        onChange={(event) => {
          if (locked) return;
          const typed = Number(event.target.value);
          if (event.target.value.trim() !== "" && Number.isInteger(typed)) onChange(clamp(typed));
        }}
      />
      <button
        type="button"
        aria-label={`Zwiększ ilość: ${name}`}
        aria-disabled={plusInactive || undefined}
        className={STEPPER_BUTTON}
        onClick={() => {
          if (!plusInactive) onChange(value + 1);
        }}
      >
        <Plus aria-hidden className="size-3.5" strokeWidth={1.75} />
      </button>
    </div>
  );
}
