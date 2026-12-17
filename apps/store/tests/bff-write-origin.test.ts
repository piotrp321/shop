import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { accountTestDeps, quiet } from "@/account/test-support";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie } from "@/auth/test-support";
import { getCartDeps } from "@/cart/deps";
import { cartTestDeps } from "@/cart/test-support";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));
vi.mock("@/cart/deps", () => ({ getCartDeps: vi.fn() }));

/**
 * The CSRF guard of the BFF writes (`refuseForeignWrite`) is called by every write handler on its own. The list of the
 * routes comes from the file system, so a new write route (`POST`, `PUT`, `PATCH`, `DELETE`) that does not refuse a
 * request from another origin breaks this test; no list to extend.
 */
const WRITE_METHODS = ["POST", "PUT", "PATCH", "DELETE"] as const;
const UUID = "00000000-0000-4000-8000-0000000000a1";

/** The writes without a body: the guard does not look at their `Content-Type`. A new one is added here on purpose. */
const BODYLESS = new Set([
  "PUT app/api/account/addresses/[addressId]/default/route.ts",
  "PUT app/api/account/wishlist/[productId]/route.ts",
  "POST app/auth/logout/route.ts",
]);

type Handler = (request: NextRequest, context: { params: Promise<Record<string, string>> }) => Promise<Response>;

/** Whatever a route names its path parameter, it is a valid UUID, so the guard is the only thing that can refuse. */
const anyParams = () => Promise.resolve(new Proxy({}, { get: (_target, key) => (key === "then" ? undefined : UUID) }) as Record<string, string>);

const routes = import.meta.glob<Record<string, unknown>>("../app/**/route.ts");
const writes = Object.entries(routes).flatMap(([file, load]) => WRITE_METHODS.map((method) => ({ file: file.replace("../app", "app"), method, load })));

let cart: ReturnType<typeof cartTestDeps>;
let account: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  cart = cartTestDeps();
  account = accountTestDeps();
  vi.mocked(getCartDeps).mockResolvedValue(cart.deps);
  vi.mocked(getAuthDeps).mockResolvedValue(account.deps);
  quiet();
});

describe("the writes of the BFF refuse another origin", () => {
  it("refuses every write route of the file system without calling the API", async () => {
    const cookie = await signedSessionCookie(await account.deps.sessions.create(sessionData({ accessToken: "access-9" })));
    const statuses: Record<string, number> = {};
    const noStore: Record<string, string> = {};
    for (const { file, method, load } of writes) {
      const handler = (await load())[method] as Handler | undefined;
      if (!handler) continue;
      const path = file.replace(/^app\//, "").replace(/\/route\.ts$/, "").replace(/\[[^\]]+\]/g, UUID);
      const body = method === "DELETE" ? undefined : "{}";
      const request = new NextRequest(`http://0.0.0.0:3000/${path}`, {
        method,
        body,
        headers: { cookie, origin: "https://evil.example", ...(body === undefined ? {} : { "content-type": "application/json" }) },
      });
      const response = await handler(request, { params: anyParams() });
      statuses[`${method} ${file}`] = response.status;
      noStore[`${method} ${file}`] = `${response.headers.get("cache-control")} ${response.headers.get("set-cookie")}`;
    }

    // A floor, not a count: a walk that finds nothing must not pass, and a new route needs no change here.
    expect(Object.keys(statuses).length).toBeGreaterThanOrEqual(14);
    expect(Object.entries(statuses).filter(([, status]) => status !== 403)).toEqual([]);
    // The refusal is never cached and sets no cookie.
    expect(Object.entries(noStore).filter(([, value]) => value !== "private, no-store null")).toEqual([]);
    expect(cart.calls).toEqual([]);
    expect(account.requests).toEqual([]);
  });

  it("refuses a write with a body that is not JSON, from the own origin, without calling the API", async () => {
    const cookie = await signedSessionCookie(await account.deps.sessions.create(sessionData({ accessToken: "access-9" })));
    const statuses: Record<string, number> = {};
    for (const { file, method, load } of writes) {
      const handler = (await load())[method] as Handler | undefined;
      if (!handler || method === "DELETE" || BODYLESS.has(`${method} ${file}`)) continue;
      const path = file.replace(/^app\//, "").replace(/\/route\.ts$/, "").replace(/\[[^\]]+\]/g, UUID);
      const request = new NextRequest(`http://0.0.0.0:3000/${path}`, {
        method,
        body: "{}",
        headers: { cookie, origin: "http://localhost:3000", "content-type": "text/plain" },
      });
      statuses[`${method} ${file}`] = (await handler(request, { params: anyParams() })).status;
    }

    expect(Object.entries(statuses).filter(([, status]) => status !== 403)).toEqual([]);
    expect(cart.calls).toEqual([]);
    expect(account.requests).toEqual([]);
  });
});
