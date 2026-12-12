import { onMounted, type Ref, ref } from "vue";
import { FORBIDDEN_MESSAGE } from "./useContentForm";

/**
 * The list of a kind of content: every object in one answer, without pages, in the order of the API (docs/features/content/
 * spec.md: at most 10 banners, 8 sections, 6 pages). `noun` is the plural in the genitive for the error („banerów”).
 */
export function useContentList<T>(load: () => Promise<{ data?: { items: T[] }; response: { status: number } }>, noun: string) {
  const items = ref<T[]>([]) as Ref<T[]>;
  const loading = ref(false);
  const loaded = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  // Only the newest request may change the state; an older one that finishes late is ignored.
  let latest = 0;

  async function reload(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    error.value = null;
    forbidden.value = false;
    try {
      const result = await load();
      if (request !== latest) {
        return;
      }
      if (result.data) {
        items.value = result.data.items;
        loaded.value = true;
      } else {
        forbidden.value = result.response.status === 403;
        error.value = forbidden.value ? FORBIDDEN_MESSAGE : `Nie udało się pobrać ${noun} (HTTP ${result.response.status}).`;
      }
    } catch {
      if (request === latest) {
        error.value = `Nie udało się pobrać ${noun}. Sprawdź połączenie z API.`;
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  onMounted(() => void reload());

  return { items, loading, loaded, error, forbidden, retry: reload };
}
