import type { ComponentProps, ReactNode } from "react";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";

/** The id of the title of an order screen (history, order, billing details, guest order). */
export const ACCOUNT_TITLE_ID = "account-title";

/**
 * The head of an account page as a view of the template account: its h2 (`.custom-title`) with a note to the right. The
 * title is where the focus goes once a retry removes its button.
 */
export function AccountTitle({ meta, ...props }: Omit<ComponentProps<"h2">, "id" | "tabIndex"> & { meta?: ReactNode }) {
  return (
    <div className="flex flex-wrap items-end justify-between gap-x-4 gap-y-1">
      <h2 id={ACCOUNT_TITLE_ID} tabIndex={-1} className="text-section font-semibold tracking-[-0.03em] text-balance wrap-anywhere" {...props} />
      {meta === undefined ? null : <p className="text-sm text-muted-foreground">{meta}</p>}
    </div>
  );
}

/**
 * A read that failed, with its retry. The retry removes the alert and its button, so the focus goes to the title of the
 * screen first (`ACCOUNT_TITLE_ID`), never to the body.
 */
export function LoadFailedAlert({ message, onRetry }: { message: string; onRetry: () => void }) {
  function retry() {
    document.getElementById(ACCOUNT_TITLE_ID)?.focus();
    onRetry();
  }

  return (
    <Alert variant="destructive" className="justify-items-start gap-3">
      <AlertDescription>{message}</AlertDescription>
      <Button type="button" variant="outline" onClick={retry}>
        Spróbuj ponownie
      </Button>
    </Alert>
  );
}
