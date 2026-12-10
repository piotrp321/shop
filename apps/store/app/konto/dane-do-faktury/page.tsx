import type { Metadata } from "next";
import { BillingDetailsPage } from "@/account/BillingDetailsPage";

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: "Dane do faktury",
  robots: { index: false, follow: false },
};

export default function BillingDetails() {
  return <BillingDetailsPage />;
}
