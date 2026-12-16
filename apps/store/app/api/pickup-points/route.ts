import { withCartDeps } from "@/cart/responses";
import { runPickupPointsSearch } from "@/checkout/pickup-points-bff";

/** The search of the pickup points of the checkout. */
export const GET = withCartDeps((request, deps) => runPickupPointsSearch(request, deps));
