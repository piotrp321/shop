import { onBeforeUnmount, ref } from "vue";
import { getApiClient } from "@/api/client";
import type { PickupPoint } from "./useOrderDetailsForm";

export type PickupSearchState = "idle" | "loading" | "done" | "error";

/** The length the API takes once trimmed (`GET /api/v1/admin/pickup-points`, 2 to 60 characters). */
const MIN_QUERY = 2;

/**
 * The search of pickup points for the form of the details of an order: by the beginning of a postal code or a city, on
 * the request of the staff member (a button or Enter), never by itself. Only the newest search changes the results; one
 * that ends after the form was left is ignored.
 */
export function usePickupPointSearch() {
  const query = ref("");
  const state = ref<PickupSearchState>("idle");
  const points = ref<PickupPoint[]>([]);
  const error = ref<string | null>(null);
  let latest = 0;

  async function search(): Promise<void> {
    const text = query.value.trim();
    const request = ++latest;
    if (text.length < MIN_QUERY) {
      state.value = "error";
      points.value = [];
      error.value = "Wpisz co najmniej 2 znaki: początek kodu pocztowego albo miejscowości.";
      return;
    }
    state.value = "loading";
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/pickup-points", { params: { query: { query: text } } });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        points.value = result.data.items;
        state.value = "done";
        return;
      }
      error.value = result.response.status === 403 ? "Nie masz uprawnień do wyszukiwania punktów odbioru." : `Nie udało się wyszukać punktów (HTTP ${result.response.status}).`;
    } catch {
      if (request !== latest) {
        return;
      }
      error.value = "Nie udało się wyszukać punktów. Sprawdź połączenie z API.";
    }
    points.value = [];
    state.value = "error";
  }

  onBeforeUnmount(() => {
    latest++;
  });

  return { query, state, points, error, search };
}
