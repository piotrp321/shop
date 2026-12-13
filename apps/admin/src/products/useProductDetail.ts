import { computed, onMounted, ref, shallowRef, watch } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail } from "@/api/problem";
import type { components } from "@/api/schema";
import { ownWrites } from "./ownWrites";
import { useProductPriceStock } from "./useProductPriceStock";

export type ProductDetail = components["schemas"]["ProductEditViewResponse"];
export type DetailAction = "publish" | "unpublish";

/** The result of an action for the view: the message for a toast, or the refusal to show where the action started. */
export type DetailActionResult = { status: "done"; message: string } | { status: "failed"; message: string };

const CONFLICT_MESSAGE = "Produkt zmienił się w międzyczasie – dane zostały odświeżone. Sprawdź je i spróbuj ponownie.";

/**
 * The read only preview of a product (`/products/:id`): the product (`GET /products/{id}`) and its prices and stocks
 * (`useProductPriceStock`, two requests read together), loaded in parallel. A failed read of the prices and stocks does
 * not hide the product: `priceStock.error` says it where the numbers would be. Publishing and withdrawing send the version
 * the staff member saw; the answer replaces the product and is recorded in `ownWrites` (the list waits for the index). A 409
 * reads the product again. The panel computes nothing: every number and text is the API's.
 */
export function useProductDetail(productId: () => string) {
  const product = shallowRef<ProductDetail | null>(null);
  const loading = ref(true);
  const error = ref<string | null>(null);
  const notFound = ref(false);
  const busy = ref(false);
  const priceStock = useProductPriceStock(productId);
  let request = 0;

  async function loadProduct(): Promise<void> {
    const mine = ++request;
    const id = productId();
    try {
      const result = await getApiClient().GET("/api/v1/admin/products/{id}", { params: { path: { id } } });
      if (mine !== request) {
        return;
      }
      if (result.data) {
        product.value = result.data;
        error.value = null;
        notFound.value = false;
      } else if (result.response.status === 404) {
        product.value = null;
        notFound.value = true;
        error.value = null;
      } else {
        error.value = result.response.status === 403 ? "Nie masz dostępu do produktów." : `Nie udało się pobrać produktu (HTTP ${result.response.status}).`;
      }
    } catch {
      if (mine === request) {
        error.value = "Nie udało się pobrać produktu. Sprawdź połączenie z API.";
      }
    }
  }

  async function load(): Promise<void> {
    loading.value = true;
    product.value = null;
    notFound.value = false;
    error.value = null;
    await Promise.all([loadProduct(), priceStock.load()]);
    loading.value = false;
  }

  onMounted(load);
  watch(productId, () => void load());

  async function act(action: DetailAction): Promise<DetailActionResult> {
    const current = product.value;
    if (current === null || busy.value) {
      return { status: "failed", message: "Poprzednia zmiana jest jeszcze zapisywana." };
    }
    busy.value = true;
    try {
      const path = action === "publish" ? "/api/v1/admin/products/{id}/publish" : "/api/v1/admin/products/{id}/unpublish";
      const result = await getApiClient().POST(path, { params: { path: { id: current.id } }, body: { version: current.version } });
      if (result.data) {
        product.value = result.data;
        ownWrites.record(result.data.id, result.data.version);
        return { status: "done", message: action === "publish" ? "Produkt opublikowany." : "Produkt wycofany z publikacji." };
      }
      const code = result.response.status;
      if (code === 409) {
        await loadProduct();
        return { status: "failed", message: CONFLICT_MESSAGE };
      }
      const detail = code === 403 ? "Nie masz uprawnień do zmiany produktów." : problemDetail(result.error);
      return { status: "failed", message: detail ?? `Nie udało się zapisać zmiany (HTTP ${code}).` };
    } catch {
      return { status: "failed", message: "Nie udało się zapisać zmiany. Sprawdź połączenie z API." };
    } finally {
      busy.value = false;
    }
  }

  /** The units on the shelves to sell: the sum of `available` of the variants that have a stock; null while nothing is known. */
  const available = computed(() => {
    const stocks = priceStock.rows.value.flatMap((row) => (row.stock ? [row.stock.available] : []));
    return stocks.length === 0 ? null : stocks.reduce((sum, value) => sum + value, 0);
  });

  return { product, loading, error, notFound, busy, priceStock, available, load, publish: () => act("publish"), unpublish: () => act("unpublish") };
}
