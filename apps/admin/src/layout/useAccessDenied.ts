import { onMounted, onUnmounted, ref } from "vue";
import { useRouter } from "vue-router";

/**
 * Whether the route guard marked the history entry with `key` (`history.state[key]`). The mark is read when the screen
 * opens and after every later navigation to it (a guard can send the staff member to the screen they are already on),
 * and cleared in the same history entry, because the browser keeps `history.state` over a reload and the message must
 * not come back then.
 */
function useHistoryMark(key: "denied" | "notFound") {
  const marked = ref(false);

  function read() {
    marked.value = window.history.state?.[key] === true;
    if (marked.value) {
      window.history.replaceState({ ...window.history.state, [key]: false }, "");
    }
  }

  marked.value = window.history.state?.[key] === true;
  onMounted(() => {
    if (marked.value) {
      window.history.replaceState({ ...window.history.state, [key]: false }, "");
    }
  });
  // Also after a stopped navigation: from the dashboard the guard marks the current entry and stops (router/index.ts).
  const stop = useRouter().afterEach(read);
  onUnmounted(stop);

  return marked;
}

/** The route guard sent the staff member here because the page they asked for is not for their role (`denied`). */
export function useAccessDenied() {
  return useHistoryMark("denied");
}

/** The router sent the staff member here because the address matched no page (`notFound`). */
export function useNotFound() {
  return useHistoryMark("notFound");
}
