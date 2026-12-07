import { connection } from "next/server";
import { sitemapFileResponse } from "@/seo/sitemap";

// Read on every request: the files change hourly in the bucket.

export async function GET(_request: Request, { params }: { params: Promise<{ path: string[] }> }): Promise<Response> {
  await connection();
  const { path } = await params;
  return sitemapFileResponse(path);
}
