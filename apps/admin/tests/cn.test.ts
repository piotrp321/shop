// @vitest-environment node
import { readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";
import { cn } from "@/lib/utils";

const tokens = readFileSync(new URL("../src/styles/tokens.css", import.meta.url), "utf8");
const FONT_SIZES = [...tokens.matchAll(/^\s*--text-([a-z0-9]+(?:-[a-z0-9]+)*):/gm)].map((match) => match[1]!);

describe("cn", () => {
  it.each(FONT_SIZES)("keeps the font size text-%s next to a text colour", (size) => {
    expect(cn(`text-${size}`, "text-status-success")).toBe(`text-${size} text-status-success`);
  });

  it("lets a later font size replace an earlier one", () => {
    expect(cn("text-badge", "text-sm")).toBe("text-sm");
  });
});
