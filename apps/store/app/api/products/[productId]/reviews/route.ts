import type { NextRequest } from "next/server";
import { runPublishedReviewsRead } from "@/reviews/reviews-bff";

/** A further page of the published reviews of a product (`?page=`), for „Pokaż więcej opinii”. */
export async function GET(request: NextRequest, { params }: { params: Promise<{ productId: string }> }): Promise<Response> {
  return runPublishedReviewsRead(request, (await params).productId);
}
