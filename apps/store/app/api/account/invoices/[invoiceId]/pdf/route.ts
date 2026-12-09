import { runInvoicePdf } from "@/account/orders-bff";
import { withAuthDeps } from "@/auth/responses";

/** The PDF of an invoice or a correction of the signed-in customer, as a download. */
export const GET = withAuthDeps(async (request, deps, { params }: { params: Promise<{ invoiceId: string }> }) =>
  runInvoicePdf(request, deps, (await params).invoiceId),
);
