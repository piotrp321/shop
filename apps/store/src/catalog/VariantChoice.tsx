"use client";

import { useId, useState, type ReactNode } from "react";
import type { components } from "@/api/schema";
import { AddToCartButton } from "@/cart/AddToCartButton";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { formatPrice } from "./format-price";
import { ProductPrice } from "./ProductPrice";
import { VariantCodes } from "./VariantCodes";
import { axisValues, buildChoiceVariants, chosenVariant, initialSelection, selectValue, valueState, type DetailsVariant, type Selection } from "./variant-choice";

type ProductOffer = components["schemas"]["ProductOfferResponse"];

/**
 * The variant choice of the product page and its „Do koszyka” button. One choice per axis, in the order of the axes (the
 * rules are in `variant-choice.ts`); the later axis stays disabled until the earlier ones are chosen. A product with one
 * variant shows its values as text. Under the choice are the product code and the EAN of the chosen variant (of the only
 * variant at once). `children` (the price and the level of the product, rendered on the server) stay until
 * a variant is chosen; then the page shows the price and the level of that variant. Everything shown comes from the
 * offer of the API; the page only matches the chosen values to a variant. The first render is the same for every
 * visitor, so Varnish can share the HTML. It takes only the axes and the variants of the details, not the whole object:
 * its props go into the HTML of the page (the description, the parameters and the photos are already in it once).
 */
export function VariantChoice({ axes, detailsVariants, offer, children }: { axes: string[]; detailsVariants: DetailsVariant[]; offer: ProductOffer; children: ReactNode }) {
  const variants = buildChoiceVariants(detailsVariants, offer);
  const [selection, setSelection] = useState<Selection>(() => initialSelection(variants, axes.length));
  const chosen = chosenVariant(variants, selection);
  const single = variants.length === 1;
  // The codes of the only variant at once, otherwise of the chosen one: the first render depends only on the data (the
  // chosen variant is the only purchasable one or none), so it is the same for every visitor.
  const coded = single ? detailsVariants[0] : detailsVariants.find((variant) => variant.variantId === chosen?.variantId);
  const hintId = useId();
  // Until a variant is chosen the button says why it is blocked; the controls stay in the focus order (`aria-disabled`).
  // Only when there is something to choose: a single variant or a product without axes has no hint.
  const hint = chosen === undefined && !single && axes.length > 0 ? choiceHint(axes) : null;

  return (
    <>
      {chosen !== undefined && chosen.gross !== null ? (
        <ProductPrice price={formatPrice(chosen.gross, offer.currency)} lowestPriorGross={chosen.lowestPriorGross} currency={offer.currency} level={chosen.level} />
      ) : (
        children
      )}
      {single ? (
        <ul className="flex flex-col gap-1 text-base">
          {axes.map((axis, index) => (
            <li key={axis}>
              {axis}: {variants[0].values[index]}
            </li>
          ))}
        </ul>
      ) : (
        <div className="flex flex-col gap-6 pt-2">
        {axes.map((axis, index) => (
          <fieldset key={axis} className="flex flex-col">
            <legend className="mb-3 text-ui leading-6 font-semibold">
              {axis}
              {/* The chosen value, as the template; the pressed button already says it to a screen reader. */}
              {selection[index] != null && <span aria-hidden="true" className="font-normal text-soft-foreground">: {selection[index]}</span>}
            </legend>
            <div className="flex flex-wrap gap-2.5">
              {axisValues(variants, index).map((value) => {
                const state = valueState(variants, selection, index, value);
                const isChosen = selection[index] === value;
                return (
                  <Button
                    key={value}
                    type="button"
                    variant="outline"
                    aria-pressed={isChosen}
                    aria-disabled={state !== "enabled" ? true : undefined}
                    onClick={() => setSelection(selectValue(variants, selection, index, value))}
                    className={cn(
                      "h-auto min-h-11 min-w-11 rounded-full border-input bg-card px-4.5 py-2.5 text-ui leading-6 font-medium text-soft-foreground",
                      isChosen && "border-foreground bg-foreground text-card hover:border-foreground hover:bg-foreground",
                      state === "unavailable" && "border-dashed line-through",
                    )}
                  >
                    {value}
                    {state === "unavailable" ? (
                      <>
                        {" "}
                        <span className="text-xs font-normal">niedostępny</span>
                      </>
                    ) : null}
                  </Button>
                );
              })}
            </div>
          </fieldset>
        ))}
        </div>
      )}
      <AddToCartButton key={chosen?.variantId ?? ""} variantId={chosen?.variantId ?? null} size="lg" className="mt-2" describedBy={hint === null ? undefined : hintId} />
      {hint !== null && (
        <p id={hintId} className="-mt-3 text-sm text-soft-foreground">
          {hint}
        </p>
      )}
      {coded !== undefined && <VariantCodes variant={coded} />}
    </>
  );
}

/** „Wybierz kolor i rozmiar.”: the axes of the product (names from the API) in their order. */
function choiceHint(axes: string[]): string {
  const names = axes.map((axis) => axis.toLocaleLowerCase("pl"));
  const list = names.length > 1 ? `${names.slice(0, -1).join(", ")} i ${names[names.length - 1]}` : names[0];
  return `Wybierz ${list}.`;
}
