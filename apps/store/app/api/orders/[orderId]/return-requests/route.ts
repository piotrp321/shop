import { runGuestReturnRequest } from "@/account/return-requests-bff";
import { withAuthDeps } from "@/auth/responses";

/** A return or complaint request of an order of a guest, by the access token of the link of its status page. */
export const POST = withAuthDeps(async (request, deps, { params }: { params: Promise<{ orderId: string }> }) =>
  runGuestReturnRequest(request, deps, (await params).orderId),
);
