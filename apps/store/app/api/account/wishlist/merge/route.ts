import { withAuthDeps } from "@/auth/responses";
import { runWishlistMerge } from "@/wishlist/wishlist-bff";

/** Joins the list of a guest to the favourites of the signed-in customer. */
export const POST = withAuthDeps((request, deps) => runWishlistMerge(request, deps));
