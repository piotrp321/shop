import type { components } from "@/api/schema";

type DetailsVariant = components["schemas"]["ProductDetailsVariant"];

/**
 * „Kod produktu: <SKU>” and „EAN: <EAN>” of a variant, each only when it is not empty; nothing when both are empty. The EAN
 * is shown whatever it is: the card does not judge it (the structured data takes the `gtin` of the API instead).
 */
export function VariantCodes({ variant }: { variant: Pick<DetailsVariant, "sku" | "ean"> }) {
  if (variant.sku === "" && variant.ean === "") {
    return null;
  }
  return (
    <dl data-testid="variant-codes" className="grid gap-1.5 text-sm wrap-anywhere">
      {variant.sku !== "" && (
        <div className="flex gap-3">
          <dt className="w-24 shrink-0 text-soft-foreground">Kod produktu</dt>
          <dd className="min-w-0 font-medium">{variant.sku}</dd>
        </div>
      )}
      {variant.ean !== "" && (
        <div className="flex gap-3">
          <dt className="w-24 shrink-0 text-soft-foreground">EAN</dt>
          <dd className="min-w-0 font-medium">{variant.ean}</dd>
        </div>
      )}
    </dl>
  );
}
