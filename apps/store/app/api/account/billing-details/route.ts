import { runBillingDetailsChange, runBillingDetailsRead, runBillingDetailsRemove } from "@/account/billing-bff";
import { withAuthDeps } from "@/auth/responses";

/** The remembered billing details of the signed-in customer: read, save, forget. */
export const GET = withAuthDeps((request, deps) => runBillingDetailsRead(request, deps));
export const PUT = withAuthDeps((request, deps) => runBillingDetailsChange(request, deps));
export const DELETE = withAuthDeps((request, deps) => runBillingDetailsRemove(request, deps));
