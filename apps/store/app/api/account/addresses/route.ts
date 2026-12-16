import { runAddressAdd, runAddressesRead } from "@/account/addresses-bff";
import { withAuthDeps } from "@/auth/responses";

/** The address book of the signed-in customer: read, add. */
export const GET = withAuthDeps((request, deps) => runAddressesRead(request, deps));
export const POST = withAuthDeps((request, deps) => runAddressAdd(request, deps));
