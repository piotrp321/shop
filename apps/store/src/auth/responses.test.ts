import { describe, expect, it, vi } from "vitest";
import { createApiClient } from "@/api/client";
import { withRequestDeadline } from "./responses";

/** A fake API that never answers; a request ends only when its signal aborts. */
function hangingApi() {
  const fetch = vi.fn(
    (input: Request) => new Promise<Response>((_resolve, reject) => input.signal.addEventListener("abort", () => reject(input.signal.reason))),
  );
  const api = (accessToken?: string) => createApiClient({ baseUrl: "http://api.test", accessToken, fetch: fetch as unknown as typeof globalThis.fetch });
  return { fetch, api };
}

describe("the deadline of one request of the BFF (K1)", () => {
  it("sends no API call once the deadline has passed, so a write the browser gave up on cannot land later", async () => {
    const { fetch, api } = hangingApi();
    const deadline = new AbortController();
    const deps = withRequestDeadline({ api }, deadline.signal);
    deadline.abort(new DOMException("The deadline passed", "TimeoutError"));

    await expect(deps.api("token").DELETE("/api/v1/me/cart/items/{variantId}", { params: { path: { variantId: "variant-1" } } })).rejects.toMatchObject({ name: "TimeoutError" });
    expect(fetch).not.toHaveBeenCalled();
  });

  it("ends an API call that is still running when the deadline passes, also one of a later client of the same request", async () => {
    const { fetch, api } = hangingApi();
    const deadline = new AbortController();
    const deps = withRequestDeadline({ api }, deadline.signal);
    const first = deps.api().GET("/api/v1/categories");
    const second = deps.api("token").GET("/api/v1/me");
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));

    deadline.abort(new DOMException("The deadline passed", "TimeoutError"));
    await expect(first).rejects.toMatchObject({ name: "TimeoutError" });
    await expect(second).rejects.toMatchObject({ name: "TimeoutError" });
  });
});
