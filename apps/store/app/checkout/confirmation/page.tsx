import type { Metadata } from "next";
import { cookies } from "next/headers";
import Link from "next/link";
import { SESSION_COOKIE } from "@/auth/cookies";
import { readAuthConfig } from "@/auth/config";
import { logFailure } from "@/auth/responses";
import { getCartDeps } from "@/cart/deps";
import { CONFIRMATION_COOKIE, type OrderConfirmation, readOrderConfirmation } from "@/checkout/cookies";
import { listPaymentProviders, type PaymentProvider } from "@/checkout/payment-api";
import { readPaymentStatus } from "@/checkout/payment-bff";
import { PaymentConfirmation, type StatusView } from "@/checkout/PaymentConfirmation";
import { Panel, ScreenBody, ScreenHead, ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { Button } from "@/components/ui/button";
import { pageTitle } from "@/site";

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: pageTitle("Potwierdzenie zamówienia"),
  robots: { index: false, follow: false },
};

async function readConfirmation(signed: string | undefined): Promise<OrderConfirmation | null> {
  if (signed === undefined) {
    return null;
  }
  try {
    return readOrderConfirmation(signed, readAuthConfig().sessionSecret);
  } catch (error) {
    logFailure("The order confirmation cannot be read", error);
    return null;
  }
}

/** The payment status of the order and the providers to pay with; a failure of either is a value, never an exception. */
async function loadPayment(confirmation: OrderConfirmation, sessionCookie: string | undefined): Promise<{ initial: StatusView; providers: PaymentProvider[] | null }> {
  try {
    const deps = await getCartDeps();
    const [read, providers] = await Promise.all([readPaymentStatus(confirmation, sessionCookie, deps), listPaymentProviders(deps.api())]);
    // A server component cannot end the session (no cookie writes while rendering), so an `unauthorized` read leaves the
    // session as it is. The page only offers the login; the next call of a BFF route that meets the same 401 (e.g. after
    // logging in again) ends the old session.
    return { initial: read.kind === "ok" ? { kind: "ok", status: read.status } : { kind: read.kind }, providers };
  } catch (error) {
    logFailure("The payment status cannot be loaded", error);
    return { initial: { kind: "failed" }, providers: null };
  }
}

/**
 * The page after the checkout: what the signed `store_order_confirmation` cookie says of the order just placed and what
 * the API says of its payment (the guest reads it with the access token of the cookie, a customer with the session).
 * The page of the browser gets the number, the e-mail and the total, the status, the providers and the link of the
 * status page of the order, the one place of the order id and of the access token of a guest (as in the e-mails).
 */
export default async function OrderConfirmationPage() {
  const jar = await cookies();
  const confirmation = await readConfirmation(jar.get(CONFIRMATION_COOKIE)?.value);

  if (confirmation === null) {
    return (
      <ScreenMain>
        <ScreenHead crumbs={[{ name: "Potwierdzenie zamówienia" }]}>
          <ScreenTitle>Zamówienie</ScreenTitle>
        </ScreenHead>
        <ScreenBody>
          <Panel className="flex flex-col items-start gap-4">
            <p className="text-lg">Nie znaleźliśmy informacji o zamówieniu.</p>
            <Button asChild variant="outline">
              <Link href="/">Wróć do sklepu</Link>
            </Button>
          </Panel>
        </ScreenBody>
      </ScreenMain>
    );
  }

  const { initial, providers } = await loadPayment(confirmation, jar.get(SESSION_COOKIE)?.value);
  const { orderId, number, email, totalGross, currency, accessToken } = confirmation;
  const id = encodeURIComponent(orderId);
  // The link of the e-mails (OrderStatusLink of the API): the token of a guest in the fragment, never sent to a server.
  const statusHref = accessToken === null ? `/konto/zamowienia/${id}` : `/zamowienie/${id}#${accessToken}`;
  return <PaymentConfirmation order={{ number, email, totalGross, currency }} initial={initial} providers={providers} statusHref={statusHref} account={accessToken === null} />;
}
