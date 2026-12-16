import { describe, expect, it } from "vitest";
import { historyLines, kindLabel } from "../src/roles/historyLines";

describe("the access history of a staff member", () => {
  it("names the TOTP operations and says what they changed", () => {
    expect(kindLabel("totp_reset")).toBe("Reset TOTP");
    expect(historyLines({ totp: true }, { totp: false }, null)).toEqual([{ kind: "removed", text: "Usunięto skonfigurowany TOTP" }]);
    expect(kindLabel("totp_exemption_granted")).toBe("Przyznanie zwolnienia z TOTP");
    expect(historyLines(null, { totpExempt: true }, null)).toEqual([{ kind: "added", text: "Zwolnienie z TOTP przyznane" }]);
    expect(kindLabel("totp_exemption_revoked")).toBe("Odebranie zwolnienia z TOTP");
    expect(historyLines({ totpExempt: true }, { totpExempt: false }, null)).toEqual([{ kind: "removed", text: "Zwolnienie z TOTP odebrane" }]);
  });
});
