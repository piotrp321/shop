import { readdirSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

/**
 * The privacy policy (`pages.polityka-prywatnosci` in apps/api/fixtures/content.yaml) names every cookie of the store;
 * the API test `YamlDemoContentSourceTest` pins the same list. A new cookie fails both until the policy names it. The
 * name is the one without the prefix `__Host-`/`__Secure-` of HTTPS (src/auth/cookies.ts).
 */
const COOKIES_IN_THE_POLICY = ["store_cart", "store_cart_notice", "store_login", "store_order_confirmation", "store_session"];

describe("cookies of the store", () => {
  it("are exactly the ones the privacy policy names", () => {
    const src = fileURLToPath(new URL("..", import.meta.url));
    const declared = readdirSync(src, { recursive: true, encoding: "utf8" })
      .filter((file) => /\.tsx?$/.test(file) && !/\.test\.tsx?$/.test(file))
      .flatMap((file) => [...readFileSync(join(src, file), "utf8").matchAll(/_COOKIE = [^;]*?"(store_[^"]+)"/g)].map((match) => match[1]));
    expect(declared.toSorted()).toEqual(COOKIES_IN_THE_POLICY);
  });
});
