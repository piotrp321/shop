import type { ComponentProps } from "react";
import { ScreenTitle } from "@/components/ScreenLayout";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";

const TITLE_ID = "account-title";

/** The title of an order screen (history, order, guest order): where the focus goes once a retry removes its button. */
export function AccountTitle(props: Omit<ComponentProps<"h1">, "id" | "tabIndex">) {
  return <ScreenTitle id={TITLE_ID} tabIndex={-1} {...props} />;
}

/**
 * A read that failed, with its retry. The retry removes the alert and its button, so the focus goes to the title of the
 * screen first (`AccountTitle`), never to the body.
 */
export function LoadFailedAlert({ message, onRetry }: { message: string; onRetry: () => void }) {
  function retry() {
    document.getElementById(TITLE_ID)?.focus();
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
