import { onMounted, ref } from "vue";

/**
 * Whether the route guard marked the history entry with `key` (`history.state[key]`). The mark is read once and cleared
 * in the same history entry, because the browser keeps `history.state` over a reload and the message must not come back
 * then.
 */
function useHistoryMark(key: "denied" | "notFound") {
  const marked = ref(window.history.state?.[key] === true);

  onMounted(() => {
    if (marked.value) {
      window.history.replaceState({ ...window.history.state, [key]: false }, "");
    }
  });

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
