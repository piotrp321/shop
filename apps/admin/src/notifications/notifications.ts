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
  export_finished: () => "Twój eksport się zakończył",
  import_awaiting_approval: () => "Twój import czeka na zatwierdzenie",
  import_finished: () => "Twój import się zakończył",
};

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
      return { name: "exports" };
    case "import_awaiting_approval":
    case "import_finished":
      return { name: "imports" };
  }
}

/** The count on the bell: up to 99, then „99+” (the API counts up to 100). */
export function countLabel(unread: number): string {
  return unread > 99 ? "99+" : String(unread);
}

export function relativeTime(occurredAt: string, now: number = Date.now()): string {
  const minutes = Math.max(0, Math.floor((now - Date.parse(occurredAt)) / 60_000));
  if (minutes < 1) {
    return "przed chwilą";
  }
  if (minutes < 60) {
    return `${minutes} min temu`;
  }
  const hours = Math.floor(minutes / 60);
  if (hours < 24) {
    return `${hours} godz. temu`;
  }
  const days = Math.floor(hours / 24);
  return days === 1 ? "wczoraj" : `${days} dni temu`;
}

/**
 * The notifications of the signed-in member: the unread count (polled while the tab is visible), the last ten of the
 * bell, and the marking as read. The API decides which notifications the member sees.
 */
export const useNotificationsStore = defineStore("notifications", () => {
  const unread = ref(0);
  const recent = ref<StaffNotification[]>([]);
  const loading = ref(false);
  const error = ref<string | null>(null);
  // One read state for the bell and the page of all: the ids marked here, whichever list shows them.
  const readIds = ref(new Set<string>());
  const shown = new Set<string>();
  // A count answers only if nothing changed it since its request left: a late poll never undoes a newer mark.
  let generation = 0;

  function isRead(notification: Pick<StaffNotification, "id" | "read">): boolean {
    return notification.read || readIds.value.has(notification.id);
  }

  /** Remembers the notifications a list shows, so that "mark all" marks them in every list. */
  function remember(items: StaffNotification[]): void {
    items.forEach((notification) => shown.add(notification.id));
  }

  /** A count of a response that left with `token`: kept only when no newer count or mark came since. */
  function countToken(): number {
    return ++generation;
  }

  function applyCount(token: number, count: number): void {
    if (token === generation) {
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
    try {
      const { data } = await getApiClient().GET("/api/v1/admin/notifications", { params: { query: { limit: RECENT } } });
      if (data) {
        recent.value = data.items;
        remember(data.items);
        applyCount(token, data.unread);
      } else {
        error.value = "Nie udało się wczytać powiadomień.";
      }
    } catch {
      error.value = "Nie udało się wczytać powiadomień.";
    } finally {
      loading.value = false;
    }
  }

  async function markRead(id: string): Promise<boolean> {
    try {
      const { response } = await getApiClient().POST("/api/v1/admin/notifications/{id}/read", { params: { path: { id } } });
      if (response.ok) {
        countToken();
        if (!readIds.value.has(id)) {
          readIds.value.add(id);
          unread.value = Math.max(0, unread.value - 1);
        }
        // Then the count of the API, which a late poll that left before the mark cannot undo.
        void refreshCount();
        return true;
      }
    } catch {
      // The notification stays unread; the click still leads to its screen.
    }
    return false;
  }

  async function markAllRead(): Promise<boolean> {
    try {
      const { response } = await getApiClient().POST("/api/v1/admin/notifications/read-all");
      if (response.ok) {
        countToken();
        shown.forEach((id) => readIds.value.add(id));
        unread.value = 0;
        await refreshCount();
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

  return { unread, recent, loading, error, isRead, remember, countToken, applyCount, refreshCount, loadRecent, markRead, markAllRead, startPolling };
});
