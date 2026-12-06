import { runGuestOrderRead } from "@/account/orders-bff";
import { withAuthDeps } from "@/auth/responses";

/** An order of a guest, by the access token of the link of its status page. */
export const GET = withAuthDeps(async (request, deps, { params }: { params: Promise<{ orderId: string }> }) =>
  runGuestOrderRead(request, deps, (await params).orderId),
);
