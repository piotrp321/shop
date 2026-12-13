import { createPinia, setActivePinia } from "pinia";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { type StaffNotification, useNotificationsStore } from "@/notifications/notifications";

const api = vi.hoisted(() => ({ GET: vi.fn(), POST: vi.fn() }));
vi.mock("@/api/client", () => ({ getApiClient: () => api }));

function notification(id: string): StaffNotification {
  return { id, type: "review_pending", subjectId: `s-${id}`, label: null, occurredAt: new Date().toISOString(), read: false };
}

/** A response the test answers when it wants: the order of the answers is the race. */
function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => (resolve = done));
  return { promise, resolve };
}

describe("notifications store", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    api.GET.mockReset();
    api.POST.mockReset().mockResolvedValue({ response: { ok: true } });
  });

  it("a poll that answers after a mark of all does not bring the old count back", async () => {
    const store = useNotificationsStore();
    const late = deferred<{ data: { unread: number } }>();
    api.GET.mockReturnValueOnce(late.promise).mockResolvedValue({ data: { unread: 0 } });

    const poll = store.refreshCount();
    await store.markAllRead();
    expect(store.unread).toBe(0);
    late.resolve({ data: { unread: 5 } });
    await poll;

    expect(store.unread).toBe(0);
  });

  it("of two polls the later one decides, whatever order they answer in", async () => {
    const store = useNotificationsStore();
    const first = deferred<{ data: { unread: number } }>();
    const second = deferred<{ data: { unread: number } }>();
    api.GET.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);

    const polls = [store.refreshCount(), store.refreshCount()];
    second.resolve({ data: { unread: 2 } });
    first.resolve({ data: { unread: 7 } });
    await Promise.all(polls);

    expect(store.unread).toBe(2);
  });

  it("a notification read in one list is read in the other, and marking all marks every list", async () => {
    const store = useNotificationsStore();
    api.GET.mockResolvedValue({ data: { unread: 0 } });
    const inBell = notification("n1");
    const onPage = [{ ...inBell }, notification("n2")];
    store.remember([inBell]);
    store.remember(onPage);

    await store.markRead("n1");
    expect(store.isRead(onPage[0]!)).toBe(true);
    expect(store.isRead(onPage[1]!)).toBe(false);

    await store.markAllRead();
    expect(store.isRead(onPage[1]!)).toBe(true);
  });
});
