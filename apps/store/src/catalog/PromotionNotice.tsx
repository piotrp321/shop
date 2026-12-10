import { cn } from "@/lib/utils";
import { Badge } from "@/components/ui/badge";
import { formatPrice } from "./format-price";

/**
 * The badge „Promocja” and the line with the lowest price of the 30 days before the reduction (the Omnibus price), always
 * together: a promotion without that price (`lowestPriorGross` is null or absent) shows neither. The text carries the
 * meaning, the colour only emphasises it. Both values come from the API; there is no regular price to strike out.
 */
export function PromotionNotice({
  lowestPriorGross,
  currency,
  badge = true,
  className,
}: {
  lowestPriorGross: number | null | undefined;
  currency: string;
  /** `false` where the badge is shown elsewhere by the same rule (over the photo of a product card, `SaleBadge`). */
  badge?: boolean;
  className?: string;
}) {
  if (!hasOmnibus(lowestPriorGross)) {
    return null;
  }
  return (
    <div className={cn("flex flex-col items-start gap-1", className)}>
      {badge && <SaleBadge />}
      <p data-testid="omnibus" className="text-xs text-muted-foreground">
        Najniższa cena z 30 dni przed obniżką: {formatPrice(lowestPriorGross, currency)}
      </p>
    </div>
  );
}

/** The pill „Promocja”: shown only with the Omnibus line, under the same condition (`hasOmnibus`). */
export function SaleBadge({ className }: { className?: string }) {
  return (
    <Badge variant="sale" data-testid="promotion-badge" className={className}>
      Promocja
    </Badge>
  );
}

/** Whether a promotion is shown at all: only one that has the Omnibus price. */
export function hasOmnibus(lowestPriorGross: number | null | undefined): lowestPriorGross is number {
  return lowestPriorGross !== null && lowestPriorGross !== undefined;
}
