import { onMounted, ref, shallowRef, watch } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail } from "@/api/problem";
import type { components } from "@/api/schema";
import { settleWrite, UNKNOWN_DISCARDED_MESSAGE } from "@/composables/formRequests";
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
      const verdict = await settleWrite(getApiClient().POST(path, { params: { path: { id: current.id } }, body: { version: current.version } }));
      if (verdict.kind === "success") {
        ownWrites.record(verdict.data.id, verdict.data.version);
        // The staff member may have gone to another product meanwhile: the answer is not that product.
        if (productId() === current.id) {
          product.value = verdict.data;
        }
        return { status: "done", message: action === "publish" ? "Produkt opublikowany." : "Produkt wycofany z publikacji." };
      }
      if (verdict.kind === "unknown") {
        await loadProduct();
        return { status: "failed", message: UNKNOWN_DISCARDED_MESSAGE };
      }
      if (verdict.status === 409) {
        await loadProduct();
        return { status: "failed", message: CONFLICT_MESSAGE };
      }
      const detail = verdict.status === 403 ? "Nie masz uprawnień do zmiany produktów." : problemDetail(verdict.body);
      return { status: "failed", message: detail ?? `Nie udało się zapisać zmiany (HTTP ${verdict.status}).` };
    } finally {
      busy.value = false;
    }
  }

  return { product, loading, error, notFound, busy, priceStock, load, publish: () => act("publish"), unpublish: () => act("unpublish") };
}
