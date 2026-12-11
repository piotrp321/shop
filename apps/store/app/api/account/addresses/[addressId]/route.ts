import { runAddressChange, runAddressRemove } from "@/account/addresses-bff";
import { withAuthDeps } from "@/auth/responses";

type Context = { params: Promise<{ addressId: string }> };

/** An address of the signed-in customer: change, remove. */
export const PUT = withAuthDeps(async (request, deps, { params }: Context) => runAddressChange(request, deps, (await params).addressId));
export const DELETE = withAuthDeps(async (request, deps, { params }: Context) => runAddressRemove(request, deps, (await params).addressId));
