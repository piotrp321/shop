import { sitemapFileResponse } from "@/seo/sitemap";

// Read on every request: the file changes hourly in the bucket.
export const dynamic = "force-dynamic";

export function GET(): Promise<Response> {
  return sitemapFileResponse();
}
