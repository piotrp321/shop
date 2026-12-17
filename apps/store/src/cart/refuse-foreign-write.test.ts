import { NextRequest } from "next/server";
import { describe, expect, it } from "vitest";
import { refuseForeignWrite } from "./bff";

/** The one full set of the CSRF guard; `tests/bff-write-origin.test.ts` shows that every write route calls it. */
const STORE = "http://localhost:3000";
const request = (headers: Record<string, string>) => new NextRequest(`${STORE}/api/x`, { method: "POST", headers });

describe("refuseForeignWrite", () => {
  it.each([
    ["without Origin", {}],
    ["from another origin", { origin: "http://evil.example" }],
    ["from the same host on another port", { origin: "http://localhost:3999" }],
    ["from the same host on another scheme", { origin: "https://localhost:3000" }],
    ["with the Origin null", { origin: "null" }],
  ])("refuses a write %s with 403", (_name, headers) => {
    expect(refuseForeignWrite(request({ ...headers, "content-type": "application/json" }), STORE, true)?.status).toBe(403);
    expect(refuseForeignWrite(request(headers), STORE, false)?.status).toBe(403);
  });

  it.each([
    ["without Content-Type", undefined],
    ["with a form Content-Type", "application/x-www-form-urlencoded"],
    ["with text/plain", "text/plain"],
    ["with multipart", "multipart/form-data; boundary=x"],
  ])("refuses a write with a body %s", (_name, contentType) => {
    const headers = { origin: STORE, ...(contentType === undefined ? {} : { "content-type": contentType }) };

    expect(refuseForeignWrite(request(headers), STORE, true)?.status).toBe(403);
  });

  it.each(["application/json", "application/json; charset=utf-8", "Application/JSON"])("lets %s from the own origin through", (contentType) => {
    expect(refuseForeignWrite(request({ origin: STORE, "content-type": contentType }), STORE, true)).toBeNull();
  });

  it("looks only at the Origin of a write without a body", () => {
    expect(refuseForeignWrite(request({ origin: STORE }), STORE, false)).toBeNull();
    expect(refuseForeignWrite(request({ origin: STORE, "content-type": "text/plain" }), STORE, false)).toBeNull();
  });
});
