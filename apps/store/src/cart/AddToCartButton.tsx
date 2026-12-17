"use client";

import { ShoppingCartIcon } from "lucide-react";
import { useState } from "react";
import { addCartItem, type CartFailure } from "@/api/client";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { announceCartChange } from "./events";
import { ADD_UNCERTAIN, CART_RATE_LIMITED, PRODUCT_GONE, SAVE_FAILED, SessionExpired } from "./messages";

// `variantId`: the variant the request was for; the message is shown only while that variant is the one on the button.
type Feedback = { kind: "added"; variantId: string } | { kind: "error"; variantId: string; failure: CartFailure; returnTo: string };

/**
 * Adds one unit of the variant to the cart (44 px on a product card, `size="lg"` the full-width button of the product page); without a variant (none chosen yet) the button is blocked. The API decides
 * whether it can be added (limits, price, availability); its answer is shown here and the header counter gets the
 * number of units from it.
 */
export function AddToCartButton({
  variantId,
  size = "default",
  className,
  describedBy,
}: {
  variantId: string | null;
  size?: "default" | "lg";
  className?: string;
  describedBy?: string;
}) {
  const [pending, setPending] = useState(false);
  const [feedback, setFeedback] = useState<Feedback | null>(null);
  // The message belongs to the variant it was made for: another variant (the tile lets the choice change) starts without one,
  // while a running request keeps the button blocked.
  const [shownFor, setShownFor] = useState(variantId);
  if (shownFor !== variantId) {
    setShownFor(variantId);
    setFeedback(null);
  }

  async function add() {
    if (variantId === null || pending) {
      return;
    }
    setPending(true);
    setFeedback(null);
    const result = await addCartItem(variantId, 1);
    if (result.status === "ok") {
      announceCartChange(result.data.totals.itemCount);
      setFeedback({ kind: "added", variantId });
    } else {
      setFeedback({ kind: "error", variantId, failure: result, returnTo: window.location.pathname + window.location.search });
    }
    setPending(false);
  }

  return (
    <div className={cn("flex flex-col gap-1", className)}>
      {/* Without a variant and during a request the button is `aria-disabled`, not `disabled`: it stays in the focus order
          and keeps the focus; `describedBy` says why it is blocked. */}
      <Button
        type="button"
        size={size}
        aria-disabled={variantId === null || pending ? true : undefined}
        aria-describedby={describedBy}
        onClick={() => void add()}
      >
        {/* The large button of the product page has the cart of the template before its text. */}
        {size === "lg" && <ShoppingCartIcon aria-hidden className="size-4.5" />}
        Do koszyka
      </Button>
      {feedback?.kind === "added" && feedback.variantId === variantId ? (
        <p role="status" className="text-xs text-success">
          Dodano do koszyka
        </p>
      ) : null}
      {feedback?.kind === "error" && feedback.variantId === variantId ? (
        <p role="alert" className="text-xs text-destructive">
          {errorMessage(feedback)}
        </p>
      ) : null}
    </div>
  );
}

function errorMessage({ failure, returnTo }: { failure: CartFailure; returnTo: string }) {
  switch (failure.status) {
    case "conflict":
      return failure.detail ?? SAVE_FAILED;
    case "not_found":
      return PRODUCT_GONE;
    case "rate_limited":
      return CART_RATE_LIMITED;
    case "unauthorized":
      return <SessionExpired returnTo={returnTo} />;
    case "failed":
      return ADD_UNCERTAIN;
  }
}
