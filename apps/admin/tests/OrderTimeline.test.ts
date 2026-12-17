import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import type { components } from "@/api/schema";
import OrderTimeline from "@/orders/OrderTimeline.vue";

type StatusChange = components["schemas"]["BackofficeOrderTimelineStatus"];
type Note = components["schemas"]["BackofficeOrderTimelineNote"];
type Restock = components["schemas"]["BackofficeOrderTimelineRestock"];
type ReturnEntry = components["schemas"]["BackofficeOrderTimelineReturn"];
type OrderReturn = components["schemas"]["BackofficeOrderReturn"];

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
    expect(rows.map((row) => row.get("[data-testid=history-change]").text())).toEqual(["Czeka na płatność", "Czeka na płatność → Do wysłania", "Do wysłania → Wysłane"]);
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
    expect(badges.map((badge) => badge.text())).toEqual(["Do wysłania", "Anulowane"]);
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
    const restock: Restock = { type: "restock", returnId: "r-1", sequence: 1, restockedAt: "2026-11-11T08:00:00+00:00", staffId: "s3", staffUsername: "marek", note: null };
    const wrapper = mount(OrderTimeline, {
      props: {
        timeline: [change({ from: "delivered", to: "returned" }), note({ noteId: "n-1", occurredAt: "2026-11-11T07:00:00+00:00" }), restock, note({ noteId: "n-2", occurredAt: "2026-11-11T09:00:00+00:00" })],
        lines: [],
      },
    });

    expect(wrapper.findAll("ol > li").map((entry) => entry.attributes("data-testid"))).toEqual(["history-row", "timeline-note", "history-restock", "timeline-note"]);
    expect(wrapper.get("[data-testid=history-restock] [data-testid=history-actor]").text()).toBe("marek");
  });

  it("shows a return and its restock with the number of the return and the pieces of the return the order has", () => {
    const lines = [
      { productId: "p-v-1", sku: null, image: null, variantId: "v-1", productName: "Buty", variantLabel: "czarne, 42", quantity: 3, unitGross: 100, grossBeforeDiscount: 300, discountGross: 0, lineGross: 300, promotion: null, restockedQuantity: 1, returnedQuantity: 2, returnableQuantity: 1 },
      { productId: "p-v-2", sku: null, image: null, variantId: "v-2", productName: "Bidon", variantLabel: "", quantity: 1, unitGross: 100, grossBeforeDiscount: 100, discountGross: 0, lineGross: 100, promotion: null, restockedQuantity: 0, returnedQuantity: 1, returnableQuantity: 0 },
    ];
    const returns: OrderReturn[] = [
      {
        returnId: "r-2",
        sequence: 2,
        registeredAt: "2026-11-12T10:00:00+00:00",
        staffId: "s1",
        staffUsername: "anna",
        note: "Telefon wrócił kurierem",
        lines: [
          { variantId: "v-1", quantity: 2, restockedQuantity: 1 },
          { variantId: "v-2", quantity: 1, restockedQuantity: 0 },
        ],
        refund: { amount: 300, currency: "PLN", dueAt: "2026-11-26T10:00:00+00:00", overdue: false, completedAt: null, completedByStaffId: null, completedByUsername: null, note: null },
        restock: { restockedAt: "2026-11-13T08:00:00+00:00", staffId: "s3", staffUsername: "marek", note: "Jedna para zniszczona" },
        requestId: null,
      },
    ];
    const returned: ReturnEntry = { type: "return", returnId: "r-2", sequence: 2, occurredAt: "2026-11-12T10:00:00+00:00", staffId: "s1", staffUsername: "anna", note: "Telefon wrócił kurierem" };
    const restocked: Restock = { type: "restock", returnId: "r-2", sequence: 2, restockedAt: "2026-11-13T08:00:00+00:00", staffId: "s3", staffUsername: "marek", note: "Jedna para zniszczona" };
    const wrapper = mount(OrderTimeline, { props: { timeline: [returned, restocked], lines, returns } });

    expect(wrapper.get("[data-testid=history-return-title]").text()).toBe("Zwrot 2");
    expect(wrapper.findAll("[data-testid=history-return-line]").map((line) => line.text())).toEqual(["Buty (czarne, 42): 2 szt.", "Bidon: 1 szt."]);
    expect(wrapper.get("[data-testid=history-restock-title]").text()).toBe("Przyjęto na stan towar zwrotu 2");
    expect(wrapper.findAll("[data-testid=history-restock-line]").map((line) => line.text())).toEqual(["Buty (czarne, 42): 1 z 2", "Bidon: 0 z 1"]);
  });

  it("shows a correction of the details: who, when and every field as „pole: przed → po”, with „—” for none", () => {
    const wrapper = mount(OrderTimeline, {
      props: {
        timeline: [
          change({ from: null, to: "new", actorType: "customer", staffUsername: null }),
          {
            type: "details",
            occurredAt: "2026-11-05T13:00:00+00:00",
            staffId: "s1",
            staffUsername: "ola",
            changes: [
              { field: "email", before: "jan@example.com", after: "anna@example.com" },
              { field: "billingType", before: null, after: "company" },
              { field: "city", before: null, after: null },
            ],
          },
        ],
      },
    });

    const entry = wrapper.get("[data-testid=history-details]");
    expect(entry.text()).toContain("Zmiana danych");
    expect(entry.get("[data-testid=history-actor]").text()).toBe("ola");
    expect(entry.findAll("[data-testid=history-details-change]").map((line) => line.text())).toEqual([
      "E-mail: jan@example.com → anna@example.com",
      "Faktura dla: — → Firma",
      "Miejscowość: — → —",
    ]);
  });
});
