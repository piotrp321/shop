import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { getAuthDeps } from "@/auth/deps";
import { testDeps } from "@/auth/test-support";
import { GET } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

beforeEach(() => {
  vi.mocked(getAuthDeps).mockResolvedValue(testDeps().deps);
});

describe("GET /auth/account", () => {
  it("sends the browser to the account console of the realm shop, where the customer edits the data and deletes the account", async () => {
    const response = await GET(new NextRequest("http://0.0.0.0:3000/auth/account"));

    expect(response.status).toBe(303);
    expect(response.headers.get("location")).toBe("http://localhost:8080/realms/shop/account");
    expect(response.headers.get("cache-control")).toBe("private, no-store");
  });
});
