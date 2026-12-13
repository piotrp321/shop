import { getApiClient } from "@/api/client";
import type { components, operations } from "@/api/schema";
import type { ProductSort } from "@/composables/listSort";
import type { PageRequest, PageResult } from "@/composables/useCursorPager";
import { type ExportFilters, exportFilters } from "@/csv/csvExport";

export type StockListItem = components["schemas"]["StockListItemResponse"];
export type ListedStock = components["schemas"]["ListedStockResponse"];
export type WarehouseListedStock = components["schemas"]["WarehouseListedStockResponse"];
export type StockListImage = components["schemas"]["StockListImageResponse"];
/** The levels the list is filtered by: the products with a variant out of stock or with a low stock. */
export type StockLevelFilter = NonNullable<NonNullable<operations["listStock"]["parameters"]["query"]>["level"]>;

/**
 * The query of the stock list: a part of the name (null: all), a category (null: all), the number of products per page
 * and the order (the default, by name, when it is missing). A level (null: all) excludes the name, the category and the
 * order: the API refuses them together, so only the level is sent. A warehouse (null: all) scopes the numbers of the
 * list to it and excludes the level.
 */
export interface StockQuery {
  q: string | null;
  category: string | null;
  perPage: number;
  sort?: ProductSort;
  level?: StockLevelFilter | null;
  warehouse?: string | null;
}

/**
 * A row of the stock list: one variant with the product it belongs to. `first` marks the first variant of a product,
 * the row that the list puts under the row of its product.
 */
export interface StockRow {
  productId: string;
  name: string;
  variantId: string;
  /** The SKU of the variant, empty when it has none. */
  sku: string;
  /** The values of the variant, empty for the default variant. */
  label: string;
  stock: ListedStock | null;
  first: boolean;
  /** The stock of the variant is at the level the list is filtered by (the API's `matchesLevel`). */
  matchesLevel: boolean;
  /** The units on their way in dispatched transfers (to the warehouse of the list when it is scoped to one). */
  inTransit: number;
  /** The physical units in the warehouse of the list and their level; null when the list is not scoped to one. */
  warehouse: WarehouseListedStock | null;
  /** The thumbnail of the product, null when it has no image. */
  image: StockListImage | null;
}

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do stanów magazynowych.";

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 404:
      return "Wybrana kategoria albo magazyn już nie istnieje. Wybierz inną.";
    case 400:
      return `Nieprawidłowe parametry wyszukiwania (HTTP ${status}).`;
    default:
      return `Nie udało się pobrać stanów magazynowych (HTTP ${status}).`;
  }
}

interface StockFilters {
  q?: string;
  category?: string;
  sort?: ProductSort;
  level?: StockLevelFilter;
  warehouseId?: string;
}

/**
 * The filters and the order of the list as the API takes them, for the list and its export: a level alone, the default
 * order not sent.
 */
function stockFilters(query: StockQuery): StockFilters {
  const filters: StockFilters = {};
  if (query.level) {
    filters.level = query.level;
    return filters;
  }
  if (query.q !== null) {
    filters.q = query.q;
  }
  if (query.category !== null) {
    filters.category = query.category;
  }
  if (query.sort !== undefined && query.sort !== "name") {
    filters.sort = query.sort;
  }
  if (query.warehouse) {
    filters.warehouseId = query.warehouse;
  }
  return filters;
}

/** The filters of the export of the stock list: the filters and the order of `query` (docs/features/csv-transfer/spec.md, P1). */
export function stockExportFilters(query: StockQuery): ExportFilters {
  return exportFilters(stockFilters(query));
}

/**
 * One page of the stock list (`GET /api/v1/admin/stock`): products, each with all its variants, `perPage` counting
 * products. The page size is always sent: the default of the API is 25, the lists of the panel start at 10. It is the
 * page source of `useCursorPager` for the stock list.
 */
export async function fetchStockPage({ query, after, signal }: PageRequest<StockQuery>): Promise<PageResult<StockListItem>> {
  const apiQuery: StockFilters & { after?: string; perPage: number } = { ...stockFilters(query), perPage: query.perPage };
  if (after) {
    apiQuery.after = after;
  }
  try {
    const result = await getApiClient().GET("/api/v1/admin/stock", { params: { query: apiQuery }, signal });
    if (result.data) {
      return { items: result.data.items, next: result.data.next, total: result.data.total, degraded: result.data.degraded };
    }
    return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
  } catch {
    return { error: "Nie udało się pobrać stanów magazynowych. Sprawdź połączenie z API." };
  }
}

/** The rows of a page: a row per variant, in the order of the products and of their variants. */
export function stockRows(items: StockListItem[]): StockRow[] {
  return items.flatMap((item) =>
    item.variants.map((variant, index) => ({
      productId: item.productId,
      name: item.name,
      variantId: variant.variantId,
      sku: variant.sku,
      label: variant.label,
      stock: variant.stock,
      first: index === 0,
      matchesLevel: variant.matchesLevel,
      inTransit: variant.inTransit,
      warehouse: variant.warehouse,
      image: item.image,
    })),
  );
}
