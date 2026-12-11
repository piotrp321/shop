"use client";

import { ChevronDown } from "lucide-react";
import { useEffect, useLayoutEffect, useId, useRef, useState, type ReactNode } from "react";
import type { components } from "@/api/schema";
import { AddToCartButton } from "@/cart/AddToCartButton";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { AvailabilityLabel, availabilityText } from "./availability-label";
import { formatPrice } from "./format-price";
import { PromotionNotice } from "./PromotionNotice";

type ProductOffer = components["schemas"]["ProductOfferResponse"];
type VariantOffer = ProductOffer["variants"][number];

/**
 * The part of an offer the tile needs on the client. The page sends it in the RSC payload of every tile, so the rest of
 * the offer, which the server renders, stays out of it.
 */
export type TileOfferData = Pick<ProductOffer, "currency" | "variantAxes"> & {
  /** `lowestPriorGross` only for a variant in a promotion that has the Omnibus price. */
  variants: (Pick<VariantOffer, "variantId" | "label" | "gross" | "level" | "purchasable"> & { lowestPriorGross?: number })[];
};

/**
 * The interactive part of a tile of a product with a purchasable variant. With one variant only, „Do koszyka” adds it.
 * With more, the tile has one action, „Wybierz wariant”; it gives way to the variants of the offer in the order of the
 * offer, without a default choice (the first available one gets the focus; a variant that cannot be bought says
 * „niedostępny” and cannot be chosen). One axis shows them as pills that wrap (more than four rows scroll inside the card), two or more as a list of
 * whole labels one under another (the offer has the label only, so it is not split into axes). The choice is a group of radio
 * buttons: one stop of the Tab key, arrows move the choice, and it can be changed. Until a choice the tile shows `children`
 * (the price and the level of the product, rendered on the server); after it the price, the promotion notice (if any)
 * and the level of the chosen variant, and „Do koszyka”. A visually hidden live region announces the expansion and every
 * choice. Everything shown comes from the offer of the API.
 */
export function TileOffer({ offer, children }: { offer: TileOfferData; children: ReactNode }) {
  const groupName = useId();
  const [expanded, setExpanded] = useState(false);
  const [chosenId, setChosenId] = useState("");
  const options = useRef<HTMLDivElement>(null);
  const single = offer.variants.length === 1 ? offer.variants[0] : undefined;
  const chosen = single ?? offer.variants.find((variant) => variant.variantId === chosenId && variant.purchasable);
  const axes = offer.variantAxes.length > 0 ? offer.variantAxes.join(", ") : "Wybierz wariant";
  const available = offer.variants.filter((variant) => variant.purchasable).length;

  // „Wybierz wariant” is gone after the click, so the focus cannot stay on it: it goes to the first variant that can be chosen.
  useLayoutEffect(() => {
    if (expanded) {
      options.current?.querySelector<HTMLInputElement>("input:not(:disabled)")?.focus();
    }
  }, [expanded]);

  let announcement = "";
  if (single === undefined && chosen !== undefined && chosen.gross !== null) {
    announcement = `Wybrano wariant: ${chosen.label}. ${formatPrice(chosen.gross, offer.currency)}, ${availabilityText(chosen.level)}.`;
  } else if (expanded) {
    const named = offer.variantAxes.length > 0 ? `: ${axes}` : "";
    announcement = `Rozwinięto wybór wariantu${named}. Dostępne warianty: ${available} z ${offer.variants.length}.`;
  }

  return (
    <>
      {single === undefined && chosen !== undefined && chosen.gross !== null ? (
        // The marker hides the badge of the „od” price on the photo of the tile (`ProductTile`).
        <div data-variant-chosen className="contents">
          <p data-testid="price" className="text-ui leading-[1.7] font-semibold tabular-nums">
            {formatPrice(chosen.gross, offer.currency)}
          </p>
          <PromotionNotice lowestPriorGross={chosen.lowestPriorGross} currency={offer.currency} />
          <AvailabilityLabel level={chosen.level} />
        </div>
      ) : (
        children
      )}
      <p role="status" aria-live="polite" aria-atomic="true" data-testid="tile-live" className="sr-only">
        {announcement}
      </p>
      <div className="mt-auto flex flex-col gap-2 pt-3">
        {single === undefined && !expanded ? (
          <Button type="button" variant="outline-primary" className="h-auto min-h-11 w-full gap-1 px-2 py-1.5 whitespace-normal max-sm:text-sm" onClick={() => setExpanded(true)}>
            Wybierz wariant
            <ChevronDown aria-hidden="true" className="size-4 max-sm:hidden" />
          </Button>
        ) : null}
        {single === undefined && expanded ? (
          <fieldset className="flex min-w-0 flex-col">
            <legend className="mb-2 text-2xs font-semibold tracking-wide text-muted-foreground uppercase">{axes}</legend>
            {/* Pills that wrap; more than four rows scroll inside the card (#850). */}
            <div
              ref={options}
              data-testid="variant-options"
              data-form={offer.variantAxes.length > 1 ? "list" : "buttons"}
              className="-m-1 flex max-h-45 flex-wrap gap-2 overflow-y-auto p-1"
            >
              {offer.variants.map((variant) => (
                <label
                  key={variant.variantId}
                  className={cn(
                    "relative flex min-h-10 max-w-full min-w-11 cursor-pointer flex-col justify-center rounded-full border border-input bg-card px-3.5 py-1 text-center text-sm leading-tight font-medium",
                    offer.variantAxes.length > 1 && "w-full rounded-lg",
                    "hover:border-foreground has-checked:border-foreground has-checked:bg-foreground has-checked:text-background",
                    "has-disabled:cursor-not-allowed has-disabled:border-dashed has-disabled:bg-transparent has-disabled:text-muted-foreground has-disabled:hover:border-input",
                    "has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-ring has-focus-visible:outline-solid",
                  )}
                >
                  <input
                    type="radio"
                    name={groupName}
                    value={variant.variantId}
                    checked={chosenId === variant.variantId}
                    disabled={!variant.purchasable}
                    onChange={() => setChosenId(variant.variantId)}
                    className="absolute inset-0 size-full cursor-[inherit] appearance-none opacity-0"
                  />
                  <span className="break-words">{variant.label}</span>
                  {variant.purchasable ? null : <span className="block text-xs">niedostępny</span>}
                </label>
              ))}
            </div>
          </fieldset>
        ) : null}
        {chosen !== undefined ? <AddToCartButton variantId={chosen.variantId} className="w-full" /> : null}
      </div>
    </>
  );
}
