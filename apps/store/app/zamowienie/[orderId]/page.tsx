import type { Metadata } from "next";
import { GuestOrderPage } from "@/account/GuestOrderPage";
import { pageTitle } from "@/site";

// A personal page: nothing in it belongs in a search index. The HTML holds no data of the order (the browser reads it
// with the access token of the fragment), so it is the same for every order.
export const metadata: Metadata = {
  title: pageTitle("Zamówienie"),
  robots: { index: false, follow: false },
};

export default async function GuestOrder({ params }: { params: Promise<{ orderId: string }> }) {
  return <GuestOrderPage orderId={(await params).orderId} />;
}
