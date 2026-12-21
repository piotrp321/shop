import { describe, expect, it } from "vitest";
import { hasPresenceMarker } from "./presence-marker";

describe("hasPresenceMarker", () => {
  it.each([
    ["the plain name of a local store", "a=b; store_present=1"],
    ["the prefixed name of a store outside a local host", "__Host-store_present=1; other=2"],
    ["spaces around the cookies", "x=1;   store_present=1  ;y=2"],
  ])("finds the marker: %s", (_name, cookies) => {
    expect(hasPresenceMarker(cookies)).toBe(true);
  });

  it.each([
    ["no cookies", ""],
    ["other cookies", "store_cart_notice=1; a=b"],
    ["a name that only contains it", "my_store_present=1; store_present_x=1"],
    ["the marker as a value", "a=store_present"],
  ])("does not find it in %s", (_name, cookies) => {
    expect(hasPresenceMarker(cookies)).toBe(false);
  });
});
