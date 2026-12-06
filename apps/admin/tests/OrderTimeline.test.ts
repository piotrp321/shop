import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import type { components } from "@/api/schema";
import OrderTimeline from "@/orders/OrderTimeline.vue";

type StatusChange = components["schemas"]["BackofficeOrderTimelineStatus"];
type Note = components["schemas"]["BackofficeOrderTimelineNote"];
type Restock = components["schemas"]["BackofficeOrderTimelineRestock"];

function change(overrides: Partial<StatusChange>): StatusChange {
  return { type: "status", from: "paid", to: "shipped", occurredAt: "2026-11-05T12:40:00+00:00", actorType: "staff", staffId: "s1", staffUsername: "anna", note: null, ...overrides };
}

function note(overrides: Partial<Note>): Note {
  return { type: "note", noteId: "n-1", text: "Klient dzwonił.", occurredAt: "2026-11-05T12:45:00+00:00", staffId: "s2", staffUsername: "ewa", ...overrides };
}

describe("OrderTimeline", () => {
  it("lists the entries in the order of the API, in an ordered list", () => {
    const wrapper = mount(OrderTimeline, {
      props: {
        timeline: [
          change({ from: null, to: "new", actorType: "customer", staffUsername: null }),
          change({ from: "new", to: "paid", actorType: "system", staffUsername: null }),
          change({ from: "paid", to: "shipped" }),
        ],
      },
    });

    expect(wrapper.find("ol").exists()).toBe(true);
    const rows = wrapper.findAll("li[data-testid=history-row]");
    expect(rows.map((row) => row.get("[data-testid=history-change]").text())).toEqual(["Czeka na płatność", "Czeka na płatność → Opłacone", "Opłacone → Wysłane"]);
  });

  it("shows the time in a <time> element with the machine-readable moment, in Polish time", () => {
    const wrapper = mount(OrderTimeline, { props: { timeline: [change({})] } });

    const time = wrapper.get("[data-testid=history-at]");
    expect(time.element.tagName).toBe("TIME");
    expect(time.attributes("datetime")).toBe("2026-11-05T12:40:00+00:00");
    expect(time.text()).toBe("05.11.2026, 13:40:00");
  });

  it("shows both statuses of a change as badges in the colours of the status", () => {
    const wrapper = mount(OrderTimeline, { props: { timeline: [change({ from: "paid", to: "cancelled" })] } });

    const badges = wrapper.get("[data-testid=history-change]").findAll("[data-slot=badge]");
    expect(badges.map((badge) => badge.text())).toEqual(["Opłacone", "Anulowane"]);
    expect(badges[0]!.classes().join(" ")).toContain("text-status-info");
    expect(badges[1]!.classes().join(" ")).toContain("text-status-danger");
  });

  it.each([
    [{ actorType: "staff", staffUsername: "anna" }, "anna"],
    [{ actorType: "staff", staffUsername: null }, "Pracownik"],
    [{ actorType: "customer", staffUsername: null }, "Klient"],
    [{ actorType: "system", staffUsername: null }, "System"],
  ] as const)("names the actor %j as %s", (actor, label) => {
    const wrapper = mount(OrderTimeline, { props: { timeline: [change(actor)] } });

    expect(wrapper.get("[data-testid=history-actor]").text()).toBe(label);
  });

  it("shows the note, and nothing for an entry without one", () => {
    const wrapper = mount(OrderTimeline, { props: { timeline: [change({ note: "Klient zrezygnował" }), change({ note: null })] } });

    const rows = wrapper.findAll("[data-testid=history-row]");
    expect(rows[0]!.get("[data-testid=history-note]").text()).toBe("Klient zrezygnował");
    expect(rows[1]!.find("[data-testid=history-note]").exists()).toBe(false);
  });

  it("keeps a long note and a word without a space inside the card", () => {
    const wrapper = mount(OrderTimeline, { props: { timeline: [change({ note: "x".repeat(500) })] } });

    expect(wrapper.get("[data-testid=history-note]").classes()).toContain("break-words");
  });

  it("renders no entries for an empty history", () => {
    const wrapper = mount(OrderTimeline, { props: { timeline: [] } });

    expect(wrapper.findAll("[data-testid=history-row]")).toHaveLength(0);
  });

  it("shows an internal note among the changes of the status in the order of the API: who, when and the text with its lines", () => {
    const wrapper = mount(OrderTimeline, {
      props: { timeline: [change({ from: null, to: "new", actorType: "customer", staffUsername: null }), note({ text: "Klient dzwonił.\nProsi o dostawę po 16." }), change({})] },
    });

    const entries = wrapper.findAll("ol > li");
    expect(entries.map((entry) => entry.attributes("data-testid"))).toEqual(["history-row", "timeline-note", "history-row"]);
    const shown = entries[1]!;
    expect(shown.get("[data-testid=history-actor]").text()).toBe("ewa");
    expect(shown.get("[data-testid=history-at]").attributes("datetime")).toBe("2026-11-05T12:45:00+00:00");
    expect(shown.get("[data-testid=history-at]").text()).toBe("05.11.2026, 13:45:00");
    const text = shown.get("[data-testid=timeline-note-text]");
    expect(text.element.textContent).toBe("Klient dzwonił.\nProsi o dostawę po 16.");
    expect(text.classes()).toEqual(expect.arrayContaining(["whitespace-pre-line", "break-words"]));
  });

  it("shows the restock where the API puts it, so a note added after it follows it", () => {
    const restock: Restock = { type: "restock", restockedAt: "2026-11-11T08:00:00+00:00", staffId: "s3", staffUsername: "marek", note: null };
    const wrapper = mount(OrderTimeline, {
      props: {
        timeline: [change({ from: "delivered", to: "returned" }), note({ noteId: "n-1", occurredAt: "2026-11-11T07:00:00+00:00" }), restock, note({ noteId: "n-2", occurredAt: "2026-11-11T09:00:00+00:00" })],
        lines: [],
      },
    });

    expect(wrapper.findAll("ol > li").map((entry) => entry.attributes("data-testid"))).toEqual(["history-row", "timeline-note", "history-restock", "timeline-note"]);
    expect(wrapper.get("[data-testid=history-restock] [data-testid=history-actor]").text()).toBe("marek");
  });
});
