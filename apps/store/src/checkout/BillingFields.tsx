import type { BillingDetails, BillingDetailsInput } from "@/api/client";
import { blockedRadio, BLOCKED_CHOICE, TextField } from "@/components/LockableFields";
import { Label } from "@/components/ui/label";
import { cn } from "@/lib/utils";

/** The billing details as typed (docs/features/invoicing/spec.md): a person has no NIP field. */
export type BillingForm = { type: BillingDetailsInput["type"]; name: string; nip: string; street: string; postalCode: string; city: string };
export type BillingField = keyof BillingForm;
type BillingText = Exclude<BillingField, "type">;

export const emptyBillingForm: BillingForm = { type: "company", name: "", nip: "", street: "", postalCode: "", city: "" };

/** The fields of the billing details, in the order of the page; the NIP only for a company. */
const BILLING_FIELDS: { name: BillingText; label: (type: BillingForm["type"]) => string; autoComplete: (type: BillingForm["type"]) => string }[] = [
  {
    name: "name",
    label: (type) => (type === "company" ? "Nazwa firmy" : "Imię i nazwisko"),
    autoComplete: (type) => (type === "company" ? "billing organization" : "billing name"),
  },
  { name: "nip", label: () => "NIP", autoComplete: () => "off" },
  { name: "street", label: () => "Ulica i numer", autoComplete: () => "billing street-address" },
  { name: "postalCode", label: () => "Kod pocztowy", autoComplete: () => "billing postal-code" },
  { name: "city", label: () => "Miejscowość", autoComplete: () => "billing address-level2" },
];
const BILLING_TYPES: { type: BillingForm["type"]; label: string }[] = [
  { type: "company", label: "Firma" },
  { type: "person", label: "Osoba prywatna" },
];

/** The id of a field of the billing details with the ids of `idPrefix`, or of the first radio of the type. */
export function billingFieldId(idPrefix: string, field: BillingField, type: BillingForm["type"]): string {
  return field === "type" ? `${idPrefix}type-${type}` : `${idPrefix}${field}`;
}

/** The fields of the billing details in the order of the page, as shown for the type. */
export function billingFocusOrder(billing: BillingForm): BillingField[] {
  return ["type", ...BILLING_FIELDS.map((field) => field.name).filter((name) => name !== "nip" || billing.type === "company")];
}

/** The form of remembered billing details. */
export function billingFormOf(details: BillingDetails): BillingForm {
  return { type: details.type, name: details.name, nip: details.nip ?? "", street: details.street, postalCode: details.postalCode, city: details.city };
}

/**
 * The errors left after a change of `changed`: a change of the type (or of whether the details are wanted) makes the
 * errors of the other fields moot; a text clears its own.
 */
export function errorsAfterChange(errors: Partial<Record<BillingField, string>>, changed: string[]): Partial<Record<BillingField, string>> {
  if (changed.some((key) => key === "type" || key === "wanted")) return {};
  const cleared = { ...errors };
  for (const key of changed) delete cleared[key as BillingField];
  return cleared;
}

/** What is sent: texts as typed; a person sends no NIP. */
export function billingInputOf(billing: BillingForm): BillingDetailsInput {
  const { type, name, nip, street, postalCode, city } = billing;
  return { type, name, ...(type === "company" ? { nip } : {}), street, postalCode, city };
}

/**
 * The choice of a company or a person and the fields of that type, in a fieldset with the legend „Dane do faktury”.
 * While the form is locked nothing changes and the focus stays.
 */
export function BillingFields({
  idPrefix,
  billing,
  errors,
  locked,
  onChange,
}: {
  idPrefix: string;
  billing: BillingForm;
  errors: Partial<Record<BillingField, string>>;
  locked: boolean;
  onChange: (patch: Partial<BillingForm>) => void;
}) {
  const typeErrorId = `${idPrefix}type-error`;
  return (
    <fieldset aria-invalid={errors.type ? true : undefined} aria-describedby={errors.type ? typeErrorId : undefined} className="flex min-w-0 flex-col gap-4">
      <legend className="mb-1 text-ui font-semibold">Dane do faktury</legend>
      <div role="radiogroup" aria-label="Faktura na" className="flex flex-wrap gap-x-6 gap-y-1">
        {BILLING_TYPES.map(({ type, label }) => (
          <Label key={type} htmlFor={billingFieldId(idPrefix, "type", type)} className={cn("min-h-11 gap-3 text-ui font-normal", locked && BLOCKED_CHOICE)}>
            <input
              id={billingFieldId(idPrefix, "type", type)}
              type="radio"
              name={`${idPrefix}type`}
              value={type}
              checked={billing.type === type}
              onChange={() => onChange({ type })}
              {...blockedRadio(locked)}
              className="size-5 accent-foreground"
            />
            {label}
          </Label>
        ))}
      </div>
      {errors.type ? (
        <p id={typeErrorId} className="text-sm text-destructive">
          {errors.type}
        </p>
      ) : null}
      {BILLING_FIELDS.filter((field) => field.name !== "nip" || billing.type === "company").map((field) => (
        <TextField
          key={field.name}
          id={billingFieldId(idPrefix, field.name, billing.type)}
          name={`billing-${field.name}`}
          label={field.label(billing.type)}
          type="text"
          autoComplete={field.autoComplete(billing.type)}
          value={billing[field.name]}
          error={errors[field.name]}
          locked={locked}
          onChange={(value) => onChange({ [field.name]: value })}
        />
      ))}
    </fieldset>
  );
}
