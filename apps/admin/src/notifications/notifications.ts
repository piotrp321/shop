import { useDocumentVisibility, useIntervalFn } from "@vueuse/core";
import { defineStore } from "pinia";
import { ref, watch } from "vue";
import type { RouteLocationRaw } from "vue-router";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type StaffNotification = components["schemas"]["NotificationResponse"];
type NotificationType = StaffNotification["type"];

/** The count is asked for every minute, only while the tab of the panel is visible (D12). */
export const POLL_INTERVAL_MS = 60_000;
/** The dropdown of the bell shows the last ten. */
export const RECENT = 10;

const TEXTS: Record<NotificationType, (label: string | null) => string> = {
  review_pending: () => "Nowa opinia czeka na moderację",
  return_request_submitted: (label) => (label ? `Nowe zgłoszenie zwrotu lub reklamacji ${label}` : "Nowe zgłoszenie zwrotu lub reklamacji"),
  refund_required: () => "Płatność czeka na ręczny zwrot",
  export_finished: (label) => withFile("Eksport gotowy do pobrania", label),
  export_failed: (label) => withFile("Eksport nieudany", label),
  export_cancelled: (label) => withFile("Eksport anulowany", label),
  import_awaiting_approval: (label) => withFile("Import czeka na zatwierdzenie", label),
  import_finished: (label) => withFile("Import zakończony", label),
  import_finished_with_errors: (label) => withFile("Import zakończony z błędami", label),
  import_failed: (label) => withFile("Import nieudany", label),
  import_cancelled: (label) => withFile("Import anulowany", label),
};

/** The label of an own export or import is the name of its file. */
function withFile(text: string, file: string | null): string {
  return file ? `${text}: ${file}` : text;
}

/** The Polish sentence of a notification; the panel builds it from the type, the API sends no text. */
export function notificationText(notification: Pick<StaffNotification, "type" | "label">): string {
  return TEXTS[notification.type](notification.label ?? null);
}

/** Where a click on a notification leads: the screen where the staff member acts on its subject. */
export function notificationTarget(notification: Pick<StaffNotification, "type" | "subjectId">): RouteLocationRaw {
  switch (notification.type) {
    case "review_pending":
      return { name: "reviews" };
    case "return_request_submitted":
      return { name: "return-request", params: { requestId: notification.subjectId } };
    case "refund_required":
      return { name: "payment-refunds" };
    case "export_finished":
      return { name: "exports", query: { status: "completed" } };
    case "export_failed":
      return { name: "exports", query: { status: "failed" } };
    case "export_cancelled":
      return { name: "exports", query: { status: "cancelled" } };
    case "import_awaiting_approval":
      return { name: "imports", query: { status: "awaiting_approval" } };
    case "import_finished":
      return { name: "imports", query: { status: "completed" } };
    case "import_finished_with_errors":
      return { name: "imports", query: { status: "completed_with_errors" } };
    case "import_failed":
      return { name: "imports", query: { status: "failed" } };
    case "import_cancelled":
      return { name: "imports", query: { status: "cancelled" } };
  }
}

/** The count on the bell: up to 99, then „99+” (the API counts up to 100). */
export function countLabel(unread: number): string {
  return unread > 99 ? "99+" : String(unread);
}

const warsawDay = new Intl.DateTimeFormat("en-CA", { timeZone: "Europe/Warsaw", year: "numeric", month: "2-digit", day: "2-digit" });

/** The number of the calendar day (Europe/Warsaw) of a moment, to compare days regardless of the hours between them. */
function warsawDayNumber(moment: number): number {
  const [year, month, day] = warsawDay.format(moment).split("-").map(Number);
  return Date.UTC(year!, month! - 1, day!) / 86_400_000;
}

/** „5 min temu” within the calendar day (Europe/Warsaw), then „wczoraj” and „N dni temu” by calendar days, not by 24 h. */
export function relativeTime(occurredAt: string, now: number = Date.now()): string {
  const then = Date.parse(occurredAt);
  if (Number.isNaN(then)) {
    return "";
  }
  const days = warsawDayNumber(now) - warsawDayNumber(then);
  if (days >= 1) {
    return days === 1 ? "wczoraj" : `${days} dni temu`;
  }
  const minutes = Math.max(0, Math.floor((now - then) / 60_000));
  if (minutes < 1) {
    return "przed chwilą";
  }
  if (minutes < 60) {
    return `${minutes} min temu`;
  }
  return `${Math.floor(minutes / 60)} godz. temu`;
}

/**
 * The notifications of the signed-in member: the unread count (polled while the tab is visible), the last ten of the
 * bell, and "mark all". The API decides which notifications the member sees and which are read: after "mark all" the
 * count and the lists shown are asked again, and a response that left before a newer request or mark is dropped.
 */
export const useNotificationsStore = defineStore("notifications", () => {
  const unread = ref(0);
  const recent = ref<StaffNotification[]>([]);
  const loading = ref(false);
  const error = ref<string | null>(null);
  /** Grows with each "mark all": a list not of the store (the page of all) loads again when it changes. */
  const marks = ref(0);
  let countGeneration = 0;
  let recentGeneration = 0;

  /** A count of a response that left with `token`: kept only when no newer count or mark came since. */
  function countToken(): number {
    return ++countGeneration;
  }

  function applyCount(token: number, count: number): void {
    if (token === countGeneration) {
      unread.value = count;
    }
  }

  async function refreshCount(): Promise<void> {
    const token = countToken();
    try {
      const { data } = await getApiClient().GET("/api/v1/admin/notifications/unread");
      if (data) {
        applyCount(token, data.unread);
      }
    } catch {
      // The next poll tries again; the bell keeps the last count.
    }
  }

  async function loadRecent(): Promise<void> {
    loading.value = true;
    error.value = null;
    const token = countToken();
    const list = ++recentGeneration;
    let data: { items: StaffNotification[]; unread: number } | undefined;
    try {
      ({ data } = await getApiClient().GET("/api/v1/admin/notifications", { params: { query: { limit: RECENT } } }));
    } catch {
      data = undefined;
    }
    if (list !== recentGeneration) {
      return;
    }
    if (data) {
      recent.value = data.items;
      applyCount(token, data.unread);
    } else {
      error.value = "Nie udało się wczytać powiadomień.";
    }
    loading.value = false;
  }

  async function markAllRead(): Promise<boolean> {
    try {
      const { response } = await getApiClient().POST("/api/v1/admin/notifications/read-all");
      if (response.ok) {
        marks.value++;
        // What the bell shows and the count, again from the API; what left before the mark is dropped.
        await Promise.all([refreshCount(), recent.value.length > 0 || loading.value ? loadRecent() : Promise.resolve()]);
        return true;
      }
    } catch {
      // Reported by the caller.
    }
    return false;
  }

  /** Starts the polling of the count; it runs while the tab is visible and asks at once when the tab shows again. */
  function startPolling(): void {
    const visibility = useDocumentVisibility();
    const { pause, resume } = useIntervalFn(() => void refreshCount(), POLL_INTERVAL_MS, { immediate: false });
    watch(
      visibility,
      (state) => {
        if (state === "visible") {
          void refreshCount();
          resume();
        } else {
          pause();
        }
      },
      { immediate: true },
    );
  }

  return { unread, recent, loading, error, marks, countToken, applyCount, refreshCount, loadRecent, markAllRead, startPolling };
});
