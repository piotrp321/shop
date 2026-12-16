import { flushPromises, type VueWrapper } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import SystemView from "@/views/SystemView.vue";
import { callsTo, messages, mocks, mountScreen, serveSystem, serviceNames, SYSTEM, system, transport, transportNames } from "./dashboardSupport";

vi.mock("@/api/client", async () => {
  const { mocks: shared } = await import("./dashboardMocks");
  return { getApiClient: () => ({ GET: shared.get }) };
});

const mountSystem = () => mountScreen(SystemView, ["admin"], "/system");

describe("SystemView", () => {
  let wrapper: VueWrapper | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
  });

  it("has „Stan systemu” as the only H1 and the crumbs Pulpit › Stan systemu", async () => {
    serveSystem(system());
    wrapper = await mountSystem();

    expect(wrapper.findAll("h1").map((heading) => heading.text())).toEqual(["Stan systemu"]);
    const crumbs = wrapper.get("nav[aria-label=Okruszki]");
    expect(crumbs.findAll("li:not([role=presentation])").map((item) => item.text())).toEqual(["Pulpit", "Stan systemu"]);
    expect(crumbs.get("[aria-current=page]").text()).toBe("Stan systemu");
  });

  it("shows the services in the API order, named in Polish", async () => {
    serveSystem(system());
    wrapper = await mountSystem();

    const services = wrapper.findAll("[data-testid=service]");
    expect(services.map((service) => service.get("[data-testid=service-name]").text())).toEqual([
      "Baza danych (PostgreSQL)",
      "Pamięć podręczna (Redis)",
      "Wyszukiwarka (Elasticsearch)",
      "Kolejka wiadomości (RabbitMQ)",
      "Logowanie (Keycloak)",
      "Magazyn plików (Garage)",
      "Obrazy (imgproxy)",
      "Poczta (Mailpit)",
    ]);
    expect(services).toHaveLength(serviceNames.length);
  });

  it("says „Działa” in the success colour with the latency of a service that is up", async () => {
    serveSystem(system());
    wrapper = await mountSystem();

    const first = wrapper.findAll("[data-testid=service]")[0];
    const status = first?.get("[data-testid=service-tag]");
    expect(status?.text()).toBe("Działa");
    expect(status?.classes()).toContain("text-status-success");
    expect(first?.text()).toContain("1 ms");
    expect(wrapper.findAll("[data-testid=service-tag]").map((tag) => tag.text())).toEqual(Array(8).fill("Działa"));
  });

  it("says „Nie działa” in the danger colour and shows no latency for a service that is down", async () => {
    const services = system().services.map((service) => (service.name === "redis" ? { ...service, status: "down" as const, latencyMs: null } : service));
    serveSystem(system({ services }));
    wrapper = await mountSystem();

    const redis = wrapper.findAll("[data-testid=service]")[1];
    const status = redis?.get("[data-testid=service-tag]");
    expect(status?.text()).toBe("Nie działa");
    expect(status?.classes()).toContain("text-status-danger");
    expect(redis?.text()).not.toContain("ms");
  });

  it("shows a skeleton and no section while the status is loading", async () => {
    mocks.get.mockReturnValue(new Promise(() => {}));
    wrapper = await mountSystem();

    expect(wrapper.find("[data-testid=system-loading]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=messages]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=dashboard-error]").exists()).toBe(false);
  });

  it("says there are no queues when the list is empty", async () => {
    serveSystem(system({ queues: [] }));
    wrapper = await mountSystem();

    expect(wrapper.get("[data-testid=queues]").text()).toContain("Brak kolejek.");
  });

  it("says „Brak danych o kolejkach” when queues is null", async () => {
    serveSystem(system({ queues: null }));
    wrapper = await mountSystem();

    expect(wrapper.text()).toContain("Brak danych o kolejkach");
    expect(wrapper.find("[data-testid=queues]").exists()).toBe(false);
  });

  describe("messages", () => {
    const mountMessages = async (overrides: Parameters<typeof messages>[0] = {}) => {
      serveSystem(system({ messages: messages(overrides) }));
      wrapper = await mountSystem();
      return wrapper;
    };

    it("has a „Wiadomości” section with a heading", async () => {
      const view = await mountMessages();

      const section = view.get("[data-testid=messages]");
      expect(section.get("h2").text()).toBe("Wiadomości");
      expect(section.attributes("aria-labelledby")).toBe(section.get("h2").attributes("id"));
    });

    it("says „Brak” for no failed messages, in no danger tone", async () => {
      const view = await mountMessages();

      const count = view.get("[data-testid=failed-count]");
      expect(count.text()).toBe("Brak");
      expect(count.classes()).not.toContain("text-status-danger");
      expect(view.find("[data-testid=failed-oldest]").exists()).toBe(false);
    });

    it("shows the number of failed messages in the danger tone, with the date of the oldest in the time zone of the browser", async () => {
      const oldestAt = "2026-11-18T09:05:07+00:00";
      const view = await mountMessages({ healthy: false, failed: { count: 12, capped: false, oldestAt } });

      const count = view.get("[data-testid=failed-count]");
      expect(count.text()).toBe("12");
      expect(count.classes()).toContain("text-status-danger");
      const date = new Date(oldestAt);
      const two = (value: number) => String(value).padStart(2, "0");
      expect(view.get("[data-testid=failed-oldest]").text()).toBe(
        `Najstarsza: ${two(date.getDate())}.${two(date.getMonth() + 1)}.${date.getFullYear()}, ${two(date.getHours())}:${two(date.getMinutes())}:${two(date.getSeconds())}`,
      );
    });

    it("shows „1000+” when the failed messages are capped", async () => {
      const view = await mountMessages({ healthy: false, failed: { count: 1000, capped: true, oldestAt: "2026-11-18T09:05:07+00:00" } });

      const count = view.get("[data-testid=failed-count]");
      expect(count.text()).toBe("1000+");
      expect(count.classes()).toContain("text-status-danger");
    });

    it("has a row for every queue of the database in the API order, named in Polish", async () => {
      const view = await mountMessages();

      const rows = view.get("[data-testid=transports]").findAll("tbody tr");
      expect(rows.map((row) => row.get("[data-testid=transport-name]").text())).toEqual([
        "Zdarzenia do wysłania",
        "Komendy opóźnione",
        "Webhooki symulatora płatności",
        "Granice promocji",
        "Zadania w tle",
      ]);
      expect(rows).toHaveLength(transportNames.length);
    });

    it("shows a queue the panel does not know under the name the API sent", async () => {
      const view = await mountMessages({ transports: [transport("reports")] });

      expect(view.get("[data-testid=transport-name]").text()).toBe("reports");
    });

    it("shows the ready messages, „1000+” when capped, and the age of the oldest", async () => {
      const view = await mountMessages({
        transports: [
          transport("outbox"),
          transport("scheduled", { ready: 5, oldestReadyAgeSeconds: 42 }),
          transport("jobs", { ready: 1000, capped: true, oldestReadyAgeSeconds: 7260 }),
        ],
      });

      const rows = view.get("[data-testid=transports]").findAll("tbody tr");
      expect(rows.map((row) => [row.get("[data-testid=transport-ready]").text(), row.get("[data-testid=transport-age]").text()])).toEqual([
        ["0", "—"],
        ["5", "42 s"],
        ["1000+", "2 h"],
      ]);
    });

    it("says „W normie” in the success tone and „Zator” in the danger tone as the API says with stalled", async () => {
      const view = await mountMessages({
        healthy: false,
        transports: [transport("outbox"), transport("jobs", { ready: 3, oldestReadyAgeSeconds: 900, stalled: true })],
      });

      const states = view.findAll("[data-testid=transport-state]");
      expect(states.map((state) => state.text())).toEqual(["W normie", "Zator"]);
      expect(states[0]?.classes()).toContain("text-status-success");
      expect(states[1]?.classes()).toContain("text-status-danger");
    });

    it("does not judge a queue by its age: a long wait without stalled is „W normie”", async () => {
      const view = await mountMessages({ transports: [transport("outbox", { ready: 1, oldestReadyAgeSeconds: 100000 })] });

      expect(view.get("[data-testid=transport-state]").text()).toBe("W normie");
    });

    it("says „Kolejki działają” when healthy, in a status the screen reader announces", async () => {
      const view = await mountMessages();

      const summary = view.get("[data-testid=messages-summary]");
      expect(summary.text()).toBe("Kolejki działają");
      expect(summary.attributes("role")).toBe("status");
      expect(summary.classes()).toContain("text-status-success");
    });

    it("says „Wymaga uwagi” when not healthy, even with no queue stalled", async () => {
      const view = await mountMessages({ healthy: false, failed: { count: 1, capped: false, oldestAt: "2026-11-18T09:05:07+00:00" } });

      const summary = view.get("[data-testid=messages-summary]");
      expect(summary.text()).toBe("Wymaga uwagi");
      expect(summary.classes()).toContain("text-status-warning");
    });
  });

  it("shows the queues of the broker with the number of messages and no column of consumers", async () => {
    serveSystem(system());
    wrapper = await mountSystem();

    const queues = wrapper.get("[data-testid=queues]");
    expect(queues.findAll("thead th").map((cell) => cell.text())).toEqual(["Nazwa", "Wiadomości"]);
    expect(queues.findAll("tbody tr").map((row) => row.findAll("td").map((cell) => cell.text()))).toEqual([["events", "7"]]);
    expect(wrapper.text()).not.toContain("Konsumenci");
  });

  it("shows the revision of the build, shortened, and nothing when the build did not set it", async () => {
    serveSystem(system());
    wrapper = await mountSystem();
    expect(wrapper.get("[data-testid=release]").text()).toContain("0123456");
    expect(wrapper.get("[data-testid=release]").text()).not.toContain("01234567");
  });

  it("shows a release that is not a revision as it is", async () => {
    serveSystem(system({ release: "1.0.0+local" }));
    wrapper = await mountSystem();
    expect(wrapper.get("[data-testid=release]").text()).toContain("1.0.0+local");
    wrapper.unmount();

    serveSystem(system({ release: null }));
    wrapper = await mountSystem();
    expect(wrapper.find("[data-testid=release]").exists()).toBe(false);
  });

  it("asks only for the system status, once, and does not poll", async () => {
    vi.useFakeTimers();
    try {
      serveSystem(system());
      wrapper = await mountSystem();
      await vi.advanceTimersByTimeAsync(5 * 60_000);

      expect(mocks.get.mock.calls.map(([path]) => path)).toEqual([SYSTEM]);
    } finally {
      vi.useRealTimers();
    }
  });

  it("reads again on „Odśwież” and does not send a second request while one is running", async () => {
    serveSystem(system());
    wrapper = await mountSystem();
    let release: (value: { data: ReturnType<typeof system>; response: { status: number } }) => void = () => undefined;
    mocks.get.mockImplementation(
      () =>
        new Promise((resolve) => {
          release = resolve;
        }),
    );

    await wrapper.get("[data-testid=refresh]").trigger("click");
    await wrapper.get("[data-testid=refresh]").trigger("click");
    expect(callsTo(SYSTEM)).toHaveLength(2);

    release({ data: system(), response: { status: 200 } });
    await flushPromises();
    expect(wrapper.get("[data-testid=refresh]").attributes("aria-busy")).toBe("false");
  });

  it("keeps the data on screen and names its time when a refresh fails", async () => {
    serveSystem(system());
    wrapper = await mountSystem();
    mocks.get.mockImplementation(async () => ({ error: { status: 503 }, response: { status: 503 } }));

    await wrapper.get("[data-testid=refresh]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=dashboard-error]").text()).toContain("mogą być nieaktualne");
    expect(wrapper.findAll("[data-testid=service]")).toHaveLength(serviceNames.length);
  });

  it("says the screen is for administrators when the API refuses with 403, and shows no data", async () => {
    mocks.get.mockImplementation(async () => ({ error: { status: 403 }, response: { status: 403 } }));
    wrapper = await mountSystem();

    expect(wrapper.get("[data-testid=dashboard-error]").text()).toContain("dla administratorów");
    expect(wrapper.findAll("[data-testid=service]")).toHaveLength(0);
  });
});
