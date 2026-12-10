import { loadMenuTree } from "@/catalog/category-tree";

/**
 * The panels of the department menu (levels 1 to 3 of the category tree) for the browser, read when a panel opens
 * first (spec: docs/features/visual-design/spec.md, "Nagłówek"). The pages carry only the departments, so the tree is
 * not in the HTML and the RSC payload of every page. The tree is read through Varnish like the pages read it; the
 * browser keeps the answer for a minute. A failure is a 503 that the menu shows as an error with a retry, never a
 * cached empty menu.
 */

// Run on every request (the build has no API), never a prerendered response.
export const dynamic = "force-dynamic";

export async function GET(): Promise<Response> {
  try {
    return Response.json(await loadMenuTree(), { headers: { "Cache-Control": "public, max-age=60" } });
  } catch (error) {
    const reason = error instanceof Error ? error.message : "unknown error";
    console.error(`The menu tree could not be read (${reason}).`);
    return Response.json({ detail: "Nie udało się wczytać kategorii." }, { status: 503, headers: { "Cache-Control": "private, no-store" } });
  }
}
