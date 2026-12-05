import { sitemapFileResponse } from "@/seo/sitemap";

// Read on every request: the files change hourly in the bucket.
export const dynamic = "force-dynamic";

export async function GET(_request: Request, { params }: { params: Promise<{ path: string[] }> }): Promise<Response> {
  const { path } = await params;
  return sitemapFileResponse(path);
}
