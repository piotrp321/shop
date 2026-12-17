import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import NotificationBell from "@/notifications/NotificationBell.vue";
import { countLabel, notificationTarget, notificationText, POLL_INTERVAL_MS, relativeTime } from "@/notifications/notifications";

const api = vi.hoisted(() => ({ GET: vi.fn(), POST: vi.fn() }));
vi.mock("@/api/client", () => ({ getApiClient: () => api }));

const empty = { template: "<div />" };
let wrapper: VueWrapper | undefined;
let visibility: DocumentVisibilityState = "visible";

const REVIEW = { id: "n1", type: "review_pending", subjectId: "r1", label: null, occurredAt: new Date().toISOString(), read: false };

function setVisibility(state: DocumentVisibilityState): void {
  visibility = state;
  document.dispatchEvent(new Event("visibilitychange"));
}

async function mountBell() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", component: empty },
      { path: "/reviews", name: "reviews", component: empty },
      { path: "/notifications", name: "notifications", component: empty },
    ],
  });
  await router.push("/");
  setActivePinia(createPinia());
  wrapper = mount(NotificationBell, { props: { buttonClass: "" }, global: { plugins: [router] }, attachTo: document.body });
  await flushPromises();
  return { wrapper, router };
}

function unreadCalls(): number {
  return api.GET.mock.calls.filter(([path]) => path === "/api/v1/admin/notifications/unread").length;
}

describe("NotificationBell", () => {
  beforeEach(() => {
    vi.useFakeTimers();
    visibility = "visible";
    vi.spyOn(document, "visibilityState", "get").mockImplementation(() => visibility);
    api.GET.mockReset().mockImplementation((path: string) =>
      Promise.resolve({ data: path.endsWith("/unread") ? { unread: 3 } : { items: [REVIEW], unread: 3, next: null } }),
    );
    api.POST.mockReset().mockResolvedValue({ response: { ok: true } });
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it("shows the unread count and polls it every minute only while the tab is visible", async () => {
    const { wrapper: bell } = await mountBell();
    expect(bell.get("[data-testid=notifications-count]").text()).toBe("3");
    expect(bell.get("[data-testid=notifications]").attributes("aria-label")).toBe("Powiadomienia, nieprzeczytane: 3");
    expect(unreadCalls()).toBe(1);

    await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
    expect(unreadCalls()).toBe(2);

    setVisibility("hidden");
    await vi.advanceTimersByTimeAsync(3 * POLL_INTERVAL_MS);
    expect(unreadCalls()).toBe(2);

    setVisibility("visible");
    await flushPromises();
    expect(unreadCalls()).toBe(3);
  });

  it("lists the last ten on opening and a click only leads to the screen of the notification", async () => {
    const { router } = await mountBell();
    await wrapper!.get("[data-testid=notifications]").trigger("keydown", { key: "Enter" });
    await flushPromises();
    expect(api.GET).toHaveBeenCalledWith("/api/v1/admin/notifications", { params: { query: { limit: 10 } } });

    const item = document.querySelector<HTMLElement>("[data-testid=notification]")!;
    expect(item.textContent).toContain("Nowa opinia czeka na moderację");
    item.click();
    await flushPromises();

    expect(api.POST).not.toHaveBeenCalled();
    expect(router.currentRoute.value.name).toBe("reviews");
  });

  it("marks all as read and takes the count and the list again from the API", async () => {
    await mountBell();
    await wrapper!.get("[data-testid=notifications]").trigger("keydown", { key: "Enter" });
    await flushPromises();
    api.GET.mockImplementation((path: string) =>
      Promise.resolve({ data: path.endsWith("/unread") ? { unread: 0 } : { items: [{ ...REVIEW, read: true }], unread: 0, next: null } }),
    );

    document.querySelector<HTMLElement>("[data-testid=notifications-mark-all]")!.click();
    await flushPromises();

    expect(api.POST).toHaveBeenCalledWith("/api/v1/admin/notifications/read-all");
    expect(document.querySelector("[data-testid=notifications-count]")).toBeNull();
    expect(document.querySelector("[data-testid=notification]")!.hasAttribute("data-read")).toBe(true);
  });
});

describe("notification texts", () => {
  it("caps the count at 99+", () => {
    expect([countLabel(99), countLabel(100)]).toEqual(["99", "99+"]);
  });

  it("names the request number and leads to the request", () => {
    const request = { type: "return_request_submitted", subjectId: "q1", label: "R-1/1" } as const;
    expect(notificationText(request)).toBe("Nowe zgłoszenie zwrotu lub reklamacji R-1/1");
    expect(notificationTarget(request)).toEqual({ name: "return-request", params: { requestId: "q1" } });
  });

  it("names the outcome and the file of an own transfer and leads to its list in that status", () => {
    const failed = { type: "import_failed", subjectId: "i1", label: "ceny.csv" } as const;
    expect(notificationText(failed)).toBe("Import nieudany: ceny.csv");
    expect(notificationTarget(failed)).toEqual({ name: "imports", query: { status: "failed" } });
    const ready = { type: "export_finished", subjectId: "e1", label: null } as const;
    expect(notificationText(ready)).toBe("Eksport gotowy do pobrania");
    expect(notificationTarget(ready)).toEqual({ name: "exports", query: { status: "completed" } });
  });
});

describe("relativeTime", () => {
  // 2026-12-17 10:00 in Warsaw (UTC+1).
  const now = Date.parse("2026-12-17T09:00:00Z");

  it("counts minutes and hours within the calendar day", () => {
    expect(relativeTime("2026-12-17T08:59:30Z", now)).toBe("przed chwilą");
    expect(relativeTime("2026-12-17T08:30:00Z", now)).toBe("30 min temu");
    expect(relativeTime("2026-12-17T00:00:00Z", now)).toBe("9 godz. temu");
  });

  it("says wczoraj by calendar days across midnight in Warsaw, not by 24 hours", () => {
    // 23:30 on the 16th in Warsaw is 22:30Z; at 00:10 on the 17th (23:10Z) it is only 40 minutes ago, but yesterday.
    expect(relativeTime("2026-12-16T22:30:00Z", Date.parse("2026-12-16T23:10:00Z"))).toBe("wczoraj");
    // 23:30Z on the 16th is 00:30 on the 17th in Warsaw: the same day as 10:00 on the 17th.
    expect(relativeTime("2026-12-16T23:30:00Z", now)).toBe("9 godz. temu");
    // Early on the 16th, 30 hours before now: still yesterday.
    expect(relativeTime("2026-12-16T03:00:00Z", now)).toBe("wczoraj");
  });

  it("says 2 dni temu for the 15th when it is the 17th, even less than 48 hours later", () => {
    expect(relativeTime("2026-12-15T22:30:00Z", now)).toBe("2 dni temu");
    expect(relativeTime("2026-12-15T10:00:00Z", now)).toBe("2 dni temu");
  });

  it("says nothing for a moment it cannot read, instead of breaking the list", () => {
    expect(relativeTime("not a date", now)).toBe("");
  });
});
