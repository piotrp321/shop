import { runOrderInvoices } from "@/account/orders-bff";
import { withAuthDeps } from "@/auth/responses";

/** The invoices and corrections of an order of the signed-in customer. */
export const GET = withAuthDeps(async (request, deps, { params }: { params: Promise<{ orderId: string }> }) =>
  runOrderInvoices(request, deps, (await params).orderId),
);
