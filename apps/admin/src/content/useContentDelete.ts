import { ref } from "vue";
import { toast } from "vue-sonner";
import { problemDetail } from "@/api/problem";

interface Deletable {
  id: string;
  version: number;
}

type Answer = { error?: unknown; response: { status: number } };

export interface ContentDeleteOptions<T extends Deletable> {
  /** The request that deletes the object at the version seen. */
  remove: (item: T) => Promise<Answer>;
  /** The list as it is now: read again after a deletion or a refusal. */
  reload: () => Promise<void>;
  /** The object as the list holds it now (after a reload), undefined when it is gone. */
  current: (id: string) => T | undefined;
  /** The text of the toast after a deletion, e.g. „Baner usunięty.”. */
  success: string;
  /** What is said when the object is already gone. */
  gone: string;
}

/**
 * The deletion of an object of a content list with a confirmation (docs/features/content/spec.md): the dialog stays
 * open while the request runs and says a refusal itself; a deletion reads the list again before the dialog closes, so
 * the focus goes to the heading of the list (the row is gone). A 409 reads the list again and keeps the dialog on the
 * object at its new version, a 404 closes the dialog on the list as it is now.
 */
export function useContentDelete<T extends Deletable>(options: ContentDeleteOptions<T>) {
  const subject = ref<T | null>(null) as { value: T | null };
  const open = ref(false);
  const busy = ref(false);
  const error = ref<string | null>(null);

  function ask(item: T): void {
    subject.value = item;
    error.value = null;
    open.value = true;
  }

  async function confirm(): Promise<void> {
    const item = subject.value;
    if (item === null || busy.value) {
      return;
    }
    busy.value = true;
    error.value = null;
    try {
      const result = await options.remove(item);
      if (result.response.status === 204) {
        await options.reload();
        toast.success(options.success);
        open.value = false;
        return;
      }
      if (result.response.status === 404) {
        await options.reload();
        toast.info(options.gone);
        open.value = false;
        return;
      }
      if (result.response.status === 409) {
        await options.reload();
        const fresh = options.current(item.id);
        if (fresh === undefined) {
          open.value = false;
          return;
        }
        subject.value = fresh;
      }
      error.value =
        result.response.status === 403
          ? "Nie masz uprawnień do usuwania treści."
          : (problemDetail(result.error) ?? `Nie udało się usunąć (HTTP ${result.response.status}).`);
    } catch {
      error.value = "Nie udało się usunąć. Sprawdź połączenie z API.";
    } finally {
      busy.value = false;
    }
  }

  return { subject, open, busy, error, ask, confirm };
}
