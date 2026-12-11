import { describe, expect, it } from "vitest";
import { cn } from "./utils";

describe("cn", () => {
  it("keeps a text size token next to a text colour (tailwind-merge knows the tokens of tokens.css)", () => {
    expect(cn("text-ui text-soft-foreground")).toBe("text-ui text-soft-foreground");
    expect(cn("text-section text-foreground", "text-primary")).toBe("text-section text-primary");
  });

  it("lets a later size, radius or shadow token replace an earlier one", () => {
    expect(cn("text-ui", "text-label")).toBe("text-label");
    expect(cn("rounded-button", "rounded-inset")).toBe("rounded-inset");
    expect(cn("shadow-card", "shadow-badge")).toBe("shadow-badge");
  });
});
