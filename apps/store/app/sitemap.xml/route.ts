import { connection } from "next/server";
import { sitemapFileResponse } from "@/seo/sitemap";

// Read on every request: the file changes hourly in the bucket.

export async function GET(): Promise<Response> {
  await connection();
  return sitemapFileResponse();
}
