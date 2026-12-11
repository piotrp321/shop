import { withAuthDeps } from "@/auth/responses";
import { runOwnReviewRead, runOwnReviewWrite } from "@/reviews/reviews-bff";

type Context = { params: Promise<{ productId: string }> };

/** The review of a product by the signed-in customer: read (with the right to review) and write. */
export const GET = withAuthDeps(async (request, deps, { params }: Context) => runOwnReviewRead(request, deps, (await params).productId));
export const PUT = withAuthDeps(async (request, deps, { params }: Context) => runOwnReviewWrite(request, deps, (await params).productId));
