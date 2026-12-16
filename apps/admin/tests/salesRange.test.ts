import { describe, expect, it } from "vitest";
import { isDay, presetRange, queryOfRange, rangeFromQuery, warsawToday } from "@/reports/salesRange";

describe("warsawToday", () => {
  it("is the day of the Polish clock, not of UTC", () => {
    expect(warsawToday(new Date("2026-12-31T23:30:00Z"))).toBe("2027-01-01");
    expect(warsawToday(new Date("2026-07-15T21:59:00Z"))).toBe("2026-07-15");
    expect(warsawToday(new Date("2026-07-15T22:00:00Z"))).toBe("2026-07-16");
  });
});

describe("presetRange", () => {
  it.each([
    ["today", "2026-03-01", "2026-03-01", "2026-03-01"],
    ["yesterday", "2026-03-01", "2026-02-28", "2026-02-28"],
    ["7d", "2026-03-01", "2026-02-23", "2026-03-01"],
    ["30d", "2026-03-30", "2026-03-01", "2026-03-30"],
    ["month", "2026-03-29", "2026-03-01", "2026-03-29"],
    ["previous-month", "2026-03-29", "2026-02-01", "2026-02-28"],
    ["previous-month", "2028-03-31", "2028-02-01", "2028-02-29"],
    ["previous-month", "2027-01-15", "2026-12-01", "2026-12-31"],
    ["year", "2026-12-11", "2026-01-01", "2026-12-11"],
  ] as const)("%s on %s is %s – %s, across the change of the clock too", (preset, today, from, to) => {
    expect(presetRange(preset, today)).toEqual({ from, to });
  });
});

describe("the range in the address", () => {
  const today = "2026-12-11";

  it("is the last 30 days without parameters or with an unknown preset", () => {
    for (const query of [{}, { range: "decade" }, { range: "custom" }, { from: "2026-01-01" }] as Record<string, string>[]) {
      expect(rangeFromQuery(query, today)).toEqual({ preset: "30d", from: "2026-11-12", to: "2026-12-11" });
    }
  });

  it("reads a preset and an own range, and writes them back", () => {
    const yesterday = rangeFromQuery({ range: "yesterday" }, today);
    expect(yesterday).toEqual({ preset: "yesterday", from: "2026-12-10", to: "2026-12-10" });
    expect(queryOfRange(yesterday)).toEqual({ range: "yesterday" });
    const own = rangeFromQuery({ from: "2025-01-01", to: "2025-06-30", range: "7d" }, today);
    expect(own).toEqual({ preset: "custom", from: "2025-01-01", to: "2025-06-30" });
    expect(queryOfRange(own)).toEqual({ from: "2025-01-01", to: "2025-06-30" });
    expect(queryOfRange(rangeFromQuery({}, today))).toEqual({});
  });
});

describe("isDay", () => {
  it.each([
    ["2026-02-28", true],
    ["2028-02-29", true],
    ["2026-02-29", false],
    ["2026-13-01", false],
    ["2026-1-01", false],
    ["", false],
  ])("%s → %s", (text, expected) => {
    expect(isDay(text)).toBe(expected);
  });
});
