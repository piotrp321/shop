import { cache } from "react";
import { CATALOG_READ_TIMEOUT_MS, createApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { type MenuCategory, menuTree } from "./menu";

type CategoryNode = components["schemas"]["CategoryNode"];

/**
 * The category tree (`GET /api/v1/categories`) through Varnish (`API_CATALOG_URL`) like the other catalog reads.
 * Throws when it cannot be read.
 */
export async function loadCategoryTree(): Promise<CategoryNode[]> {
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    throw new Error("API_CATALOG_URL is not set.");
  }
  const { data, response } = await createApiClient({ baseUrl, timeoutMs: CATALOG_READ_TIMEOUT_MS }).GET("/api/v1/categories");
  if (data === undefined) {
    throw new Error(`GET /api/v1/categories failed with status ${response.status}.`);
  }
  if (!Array.isArray(data)) {
    throw new Error("GET /api/v1/categories returned an unexpected body.");
  }
  return data;
}

/**
 * The tree shared by the layout (the menu), `generateMetadata` and the page within one request: it is read once.
 * The call has no arguments, so every caller gets the same promise. The catalog pages await it themselves, so a failed
 * read fails them (Varnish keeps no catalog page without the menu).
 */
export const loadCategoryTreeForRequest = cache(() => loadCategoryTree());

/**
 * The tree for the menu in the header. A failure is logged on the server and gives `null`: the header renders without
 * the menu and the rest of the page (the cart, for one) does not depend on the catalog.
 */
export async function loadMenuCategories(): Promise<CategoryNode[] | null> {
  try {
    return await loadCategoryTreeForRequest();
  } catch (error) {
    const reason = error instanceof Error ? error.message : "unknown error";
    console.error(`The category tree could not be read (${reason}), the header is rendered without the menu.`);
    return null;
  }
}

/** The menu tree for `GET /api/menu`. Throws like `loadCategoryTree`. */
export async function loadMenuTree(): Promise<MenuCategory[]> {
  return menuTree(await loadCategoryTree());
}
