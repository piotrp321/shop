import { runCartCommand } from "@/cart/bff";
import { withCartDeps } from "@/cart/responses";

/** `{ itemCount, notice, session }` for the counter and the account box in the header. */
export const GET = withCartDeps((request, deps) => runCartCommand(request, deps, { kind: "summary" }));
