import { onMounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { problemDetail, problemType, splitViolations } from "@/api/problem";
import { settleWrite, UNKNOWN_RESULT_MESSAGE, type WriteOutcome } from "@/composables/formRequests";

export type FilterableParameter = components["schemas"]["FilterableParameterList"]["items"][number];
type FilterableParameterList = components["schemas"]["FilterableParameterList"];

/** Why a write was not confirmed: at the field of the name (422, a name already on the list) or in a message of the screen. */
export type FilterableParameterProblem = { kind: "field"; message: string } | { kind: "message"; message: string };

/** How a write ended. `message` of a saved one is the text of the live status. */
export type FilterableParameterOutcome = { status: "saved"; message: string } | { status: "problem"; problem: FilterableParameterProblem };

/** What the staff member has to know after every change of the list (docs/features/search-completeness/spec.md). */
const REINDEX_NOTICE = "Sklep pokaże zmianę po zakończeniu przeindeksowania produktów w tle (przy pełnym katalogu to kilka minut).";

function refusal(status: number, body: unknown): FilterableParameterProblem {
  if (status === 422) {
    const split = splitViolations(body, (path) => path === "name", `API odrzuciło nazwę parametru (HTTP ${status}).`);
    const field = split.fields.map((violation) => violation.title).join(" ");
    return field !== "" ? { kind: "field", message: field } : { kind: "message", message: split.message ?? `API odrzuciło nazwę parametru (HTTP ${status}).` };
  }
  if (status === 403) {
    return { kind: "message", message: "Nie masz uprawnień do zmiany listy parametrów filtrowalnych." };
  }
  if (status === 404) {
    return { kind: "message", message: "Tego parametru nie ma już na liście. Odświeżyliśmy listę." };
  }
  if (status === 409) {
    // Decided by the type of the problem, never by its text.
    const type = problemType(body);
    if (type === "filterable-parameter-exists") {
      return { kind: "field", message: "Ten parametr jest już na liście (wielkość liter nie ma znaczenia)." };
    }
    if (type === "filterable-parameters-full") {
      return { kind: "message", message: "Lista ma już 500 parametrów. Usuń któryś, żeby dodać nowy." };
    }
  }
  return { kind: "message", message: problemDetail(body) ?? `Nie udało się zmienić listy (HTTP ${status}).` };
}

/**
 * The global list of filterable parameters (docs/features/search-completeness/spec.md, „Lista parametrów filtrowalnych
 * w panelu”): the list and its two writes. The API decides every rule (the name, the duplicate, the limit of 500); a write
 * answers with its outcome and never throws. A confirmed write replaces the list with the one in the answer; a refusal
 * that says the list is stale (409, 404) and a write of unknown result (no answer, a 5xx) reload it. One write runs at a
 * time (`busy`).
 */
export function useFilterableParameters() {
  const items = ref<FilterableParameter[]>([]);
  const loading = ref(false);
  const loaded = ref(false);
  const error = ref<string | null>(null);
  const busy = ref(false);
  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/filterable-parameters");
      if (request !== latest) {
        return;
      }
      if (result.data) {
        items.value = result.data.items;
        loaded.value = true;
      } else {
        items.value = [];
        loaded.value = false;
        error.value = `Nie udało się pobrać listy parametrów (HTTP ${result.response.status}).`;
      }
    } catch {
      if (request === latest) {
        items.value = [];
        loaded.value = false;
        error.value = "Nie udało się pobrać listy parametrów. Sprawdź połączenie.";
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  onMounted(() => void load());

  async function write(send: () => Promise<WriteOutcome<FilterableParameterList>>, saved: string): Promise<FilterableParameterOutcome> {
    if (busy.value) {
      return { status: "problem", problem: { kind: "message", message: "Poprzednia zmiana jeszcze trwa. Spróbuj za chwilę." } };
    }
    busy.value = true;
    try {
      const verdict = await settleWrite(send());
      if (verdict.kind === "success") {
        // Answers of reads that started earlier must not replace the list of this write.
        latest++;
        items.value = verdict.data.items;
        loaded.value = true;
        error.value = null;
        loading.value = false;
        return { status: "saved", message: `${saved} ${REINDEX_NOTICE}` };
      }
      if (verdict.kind === "unknown") {
        await load();
        return { status: "problem", problem: { kind: "message", message: UNKNOWN_RESULT_MESSAGE.replace(" Twoje zmiany zostają w formularzu.", "") } };
      }
      if (verdict.status === 409 || verdict.status === 404) {
        await load();
      }
      return { status: "problem", problem: refusal(verdict.status, verdict.body) };
    } finally {
      busy.value = false;
    }
  }

  function add(name: string): Promise<FilterableParameterOutcome> {
    return write(() => getApiClient().POST("/api/v1/admin/filterable-parameters", { body: { name } }), `Dodano parametr „${name}”.`);
  }

  function remove(name: string): Promise<FilterableParameterOutcome> {
    return write(() => getApiClient().DELETE("/api/v1/admin/filterable-parameters/{name}", { params: { path: { name } } }), `Usunięto parametr „${name}”.`);
  }

  return { items, loading, loaded, error, busy, load, add, remove };
}
