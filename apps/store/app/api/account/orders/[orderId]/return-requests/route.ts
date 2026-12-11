import { runCustomerReturnRequest } from "@/account/return-requests-bff";
import { withAuthDeps } from "@/auth/responses";

/** A return or complaint request of an order of the signed-in customer. */
export const POST = withAuthDeps(async (request, deps, { params }: { params: Promise<{ orderId: string }> }) =>
  runCustomerReturnRequest(request, deps, (await params).orderId),
);
