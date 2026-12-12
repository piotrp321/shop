import { withAuthDeps } from "@/auth/responses";
import { runWishlistRead } from "@/wishlist/wishlist-bff";

/** The favourites of the signed-in customer. */
export const GET = withAuthDeps((request, deps) => runWishlistRead(request, deps));
