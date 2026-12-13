import { ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type ReviewSummary = components["schemas"]["RatingSummary"];

/**
 * The published ratings of the whole shop over the list of reviews (docs/features/reviews/spec.md, „Panel”): one request
 * apart from the list, so its failure never stops the moderation. `refresh` asks again (after a decision, which changes
 * the ratings). A 403 hides the summary: the list says the role has no access.
 */
export function useReviewSummary() {
  const summary = ref<ReviewSummary | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  let request = 0;

  async function refresh(): Promise<void> {
    const current = ++request;
    loading.value = true;
    let failure: string | null = null;
    let data: ReviewSummary | null = null;
    let denied = false;
    try {
      const result = await getApiClient().GET("/api/v1/admin/reviews/summary");
      if (result.data) {
        data = result.data;
      } else {
        denied = result.response.status === 403;
        failure = `Nie udało się pobrać podsumowania ocen (HTTP ${result.response.status}).`;
      }
    } catch {
      failure = "Nie udało się pobrać podsumowania ocen. Sprawdź połączenie z API.";
    }
    // An answer to an older request never overwrites a newer one.
    if (current !== request) {
      return;
    }
    loading.value = false;
    forbidden.value = denied;
    error.value = failure;
    if (data !== null || failure === null) {
      summary.value = data;
    }
  }

  return { summary, loading, error, forbidden, refresh };
}
