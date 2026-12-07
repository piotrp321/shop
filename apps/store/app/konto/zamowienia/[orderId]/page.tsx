import type { Metadata } from "next";
import { OrderDetailPage } from "@/account/OrderDetailPage";

// Variants D and E (Cache Components): a request-time page, allowed to block (no Suspense fallback).
export const instant = false;

// A personal page: nothing in it belongs in a search index.
export const metadata: Metadata = {
  title: "Zamówienie",
  robots: { index: false, follow: false },
};

export default async function Order({ params }: { params: Promise<{ orderId: string }> }) {
  return <OrderDetailPage orderId={(await params).orderId} />;
}
