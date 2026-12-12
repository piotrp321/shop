import type { NextRequest } from "next/server";
import { runWishlistProducts } from "@/wishlist/wishlist-bff";

/** The tiles and offers of the products of a list of favourites (`?productId=` repeated), no session. */
export const GET = (request: NextRequest) => runWishlistProducts(request);
