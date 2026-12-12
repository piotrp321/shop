// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from "vitest";
import { addToAccountWishlist, loadAccountWishlist, mergeAccountWishlist, removeFromAccountWishlist } from "@/api/client";
import { forgetWishlist, resetWishlistForTests, retryWishlist, startWishlist, toggleWishlist, useWishlist } from "./wishlist-store";
import { act, renderHook } from "@testing-library/react";

vi.mock("@/api/client", () => ({
  loadAccountWishlist: vi.fn(),
  addToAccountWishlist: vi.fn(),
  removeFromAccountWishlist: vi.fn(),
  mergeAccountWishlist: vi.fn(),
}));

const A = "00000000-0000-4000-8000-00000000000a";
const B = "00000000-0000-4000-8000-00000000000b";
const JAN = { name: "Jan", email: "jan@example.com", buyer: "x" };
const flush = () => act(() => new Promise<void>((resolve) => setTimeout(resolve, 0)));

beforeEach(() => {
  window.localStorage.clear();
  resetWishlistForTests();
  vi.resetAllMocks();
});

describe("favourites of a guest", () => {
  it("keeps the ids in the browser, newest first, and announces the change", () => {
    startWishlist(null);
    const { result } = renderHook(() => useWishlist());
    act(() => toggleWishlist(A, "Czajnik"));
    act(() => toggleWishlist(B, "Kubek"));
    expect(result.current.ids).toEqual([B, A]);
    expect(JSON.parse(window.localStorage.getItem("shop.wishlist") ?? "[]")).toEqual([B, A]);
    expect(result.current.message).toBe("Dodano do ulubionych: Kubek");
    act(() => toggleWishlist(B, "Kubek"));
    expect(result.current.ids).toEqual([A]);
    expect(result.current.message).toBe("Usunięto z ulubionych: Kubek");
  });

  it("ignores junk in the storage", () => {
    window.localStorage.setItem("shop.wishlist", JSON.stringify([A, "nope", 5, A.toUpperCase()]));
    startWishlist(null);
    expect(renderHook(() => useWishlist()).result.current.ids).toEqual([A]);
  });
});

describe("favourites of a customer", () => {
  it("merges the list of the guest in one request and clears the storage only after the answer", async () => {
    window.localStorage.setItem("shop.wishlist", JSON.stringify([A]));
    vi.mocked(mergeAccountWishlist).mockResolvedValue({ status: "ok", productIds: [A, B] });
    startWishlist(JAN);
    const { result } = renderHook(() => useWishlist());
    expect(result.current.ready).toBe(false);
    expect(window.localStorage.getItem("shop.wishlist")).not.toBeNull();
    await flush();
    expect(mergeAccountWishlist).toHaveBeenCalledWith([A]);
    expect(window.localStorage.getItem("shop.wishlist")).toBeNull();
    expect(result.current).toMatchObject({ ready: true, ids: [A, B] });
  });

  it("keeps the list of the guest when the merge fails and reads the account", async () => {
    window.localStorage.setItem("shop.wishlist", JSON.stringify([A]));
    vi.mocked(mergeAccountWishlist).mockResolvedValue({ status: "failed" });
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "ok", productIds: [B] });
    startWishlist(JAN);
    await flush();
    expect(window.localStorage.getItem("shop.wishlist")).not.toBeNull();
    expect(renderHook(() => useWishlist()).result.current.ids).toEqual([B]);
  });

  it("writes to the account and rolls the change back when the API refuses", async () => {
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "ok", productIds: [] });
    startWishlist(JAN);
    await flush();
    const { result } = renderHook(() => useWishlist());
    vi.mocked(addToAccountWishlist).mockResolvedValue({ status: "limit", detail: "Lista jest pełna." });
    act(() => toggleWishlist(A, "Czajnik"));
    expect(result.current.ids).toEqual([A]);
    await flush();
    expect(result.current.ids).toEqual([]);
    expect(result.current.message).toBe("Lista jest pełna.");
    expect(result.current.error).toBe(true);

    vi.mocked(addToAccountWishlist).mockResolvedValue({ status: "ok", productIds: [A] });
    act(() => toggleWishlist(A, "Czajnik"));
    await flush();
    vi.mocked(removeFromAccountWishlist).mockResolvedValue({ status: "ok", productIds: [] });
    act(() => toggleWishlist(A, "Czajnik"));
    await flush();
    expect(removeFromAccountWishlist).toHaveBeenCalledWith(A);
    expect(result.current.ids).toEqual([]);
  });

  it("shows what the API holds after quick clicks of which some failed", async () => {
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "ok", productIds: [] });
    startWishlist(JAN);
    await flush();
    const { result } = renderHook(() => useWishlist());
    // The first write fails, the second goes through: the list of the API is the second product alone.
    vi.mocked(addToAccountWishlist).mockResolvedValueOnce({ status: "failed" }).mockResolvedValueOnce({ status: "ok", productIds: [B] });
    act(() => {
      toggleWishlist(A, "Czajnik");
      toggleWishlist(B, "Kubek");
    });
    expect(result.current.ids).toEqual([B, A]);
    await flush();
    expect(result.current.ids).toEqual([B]);

    // Both fail: the API still holds nothing, and so does the screen.
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "ok", productIds: [B] });
    vi.mocked(addToAccountWishlist).mockResolvedValue({ status: "failed" });
    act(() => {
      toggleWishlist(A, "Czajnik");
      toggleWishlist("00000000-0000-4000-8000-00000000000c", "Patelnia");
    });
    await flush();
    expect(result.current).toMatchObject({ ids: [B], error: true });
  });

  it("keeps the hearts and offers a retry when neither the write nor the list can be had", async () => {
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "ok", productIds: [] });
    startWishlist(JAN);
    await flush();
    const { result } = renderHook(() => useWishlist());
    vi.mocked(addToAccountWishlist).mockResolvedValue({ status: "failed" });
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "failed" });
    act(() => toggleWishlist(A, "Czajnik"));
    await flush();
    expect(result.current).toMatchObject({ ready: true, stale: true });

    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "ok", productIds: [B] });
    act(() => retryWishlist());
    await flush();
    expect(result.current).toMatchObject({ ready: true, stale: false, ids: [B] });
  });

  it("offers a retry when the first read of the account fails, and joins the list of the guest then", async () => {
    window.localStorage.setItem("shop.wishlist", JSON.stringify([A]));
    vi.mocked(mergeAccountWishlist).mockResolvedValue({ status: "failed" });
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "failed" });
    startWishlist(JAN);
    await flush();
    const { result } = renderHook(() => useWishlist());
    expect(result.current).toMatchObject({ ready: true, stale: true });

    vi.mocked(mergeAccountWishlist).mockResolvedValue({ status: "ok", productIds: [A, B] });
    act(() => retryWishlist());
    await flush();
    expect(result.current).toMatchObject({ stale: false, ids: [A, B] });
    expect(window.localStorage.getItem("shop.wishlist")).toBeNull();
  });
});

describe("favourites of products that are gone", () => {
  it("are dropped from the browser of a guest", () => {
    window.localStorage.setItem("shop.wishlist", JSON.stringify([A, B]));
    startWishlist(null);
    const { result } = renderHook(() => useWishlist());
    act(() => forgetWishlist([B, "00000000-0000-4000-8000-00000000000f"]));
    expect(result.current.ids).toEqual([A]);
    expect(JSON.parse(window.localStorage.getItem("shop.wishlist") ?? "[]")).toEqual([A]);
  });

  it("are removed from the account and the list of the API is shown", async () => {
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "ok", productIds: [A, B] });
    startWishlist(JAN);
    await flush();
    const { result } = renderHook(() => useWishlist());
    vi.mocked(removeFromAccountWishlist).mockResolvedValue({ status: "ok", productIds: [A] });
    act(() => forgetWishlist([B]));
    expect(result.current.ids).toEqual([A]);
    await flush();
    expect(removeFromAccountWishlist).toHaveBeenCalledWith(B);
    expect(result.current.ids).toEqual([A]);
  });
});
