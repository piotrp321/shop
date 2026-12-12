import { withAuthDeps } from "@/auth/responses";
import { runWishlistChange } from "@/wishlist/wishlist-bff";

type Context = { params: Promise<{ productId: string }> };

/** A product among the favourites of the signed-in customer: add, remove. */
export const PUT = withAuthDeps(async (request, deps, { params }: Context) => runWishlistChange(request, deps, (await params).productId, "add"));
export const DELETE = withAuthDeps(async (request, deps, { params }: Context) => runWishlistChange(request, deps, (await params).productId, "remove"));
