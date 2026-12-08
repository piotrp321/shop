import type { Metadata } from "next";
import { BillingDetailsPage } from "@/account/BillingDetailsPage";

// Prerendered at build time, like the order history: the details are read in the browser.
export const revalidate = 3600;

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: "Dane do faktury",
  robots: { index: false, follow: false },
};

export default function BillingDetails() {
  return <BillingDetailsPage />;
}
