import { runAddressMakeDefault } from "@/account/addresses-bff";
import { withAuthDeps } from "@/auth/responses";

/** Makes an address of the signed-in customer the default one. */
export const PUT = withAuthDeps(async (request, deps, { params }: { params: Promise<{ addressId: string }> }) =>
  runAddressMakeDefault(request, deps, (await params).addressId),
);
