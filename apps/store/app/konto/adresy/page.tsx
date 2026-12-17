import type { Metadata } from "next";
import { AddressesPage } from "@/account/AddressesPage";
import { pageTitle } from "@/site";

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: pageTitle("Adresy"),
  robots: { index: false, follow: false },
};

export default function Addresses() {
  return <AddressesPage />;
}
