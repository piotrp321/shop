import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent, ref } from "vue";
import { usePickingPlan } from "@/orders/usePickingPlan";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

const PLAN = "/api/v1/admin/reservations/{reservationKey}/picking-plan";

const LINES = [
  {
    variantId: "v-1",
    quantity: 3,
    warehouses: [
      { warehouseId: "w-1", code: "GLOWNY", name: "Magazyn główny", quantity: 2 },
      { warehouseId: "w-2", code: "POZNAN", name: "Poznań", quantity: 1 },
    ],
  },
  { variantId: "v-2", quantity: 1, warehouses: [] },
];

function mountPlan(initial: { orderId?: string; active?: boolean; version?: number | null } = {}) {
  const orderId = ref(initial.orderId ?? "o-1");
  const active = ref(initial.active ?? true);
  const version = ref<number | null>(initial.version ?? 2);
  let plan!: ReturnType<typeof usePickingPlan>;
  const wrapper = mount(
    defineComponent({
      setup() {
        plan = usePickingPlan(orderId, active, version);
        return () => null;
      },
    }),
  );
  return { plan, orderId, active, version, wrapper };
}

describe("usePickingPlan", () => {
  beforeEach(() => {
    mocks.get.mockReset();
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it("reads the plan of the order and gives it in the shape a shipment sends", async () => {
    mocks.get.mockResolvedValue({ data: { lines: LINES }, response: { status: 200 } });

    const { plan } = mountPlan();
    await flushPromises();

    expect(mocks.get).toHaveBeenCalledWith(PLAN, { params: { path: { reservationKey: "o-1" } } });
    expect(plan.lines.value).toEqual(LINES);
    expect(plan.picking.value).toEqual([
      { variantId: "v-1", warehouseId: "w-1", quantity: 2 },
      { variantId: "v-1", warehouseId: "w-2", quantity: 1 },
    ]);
    expect(plan.loading.value).toBe(false);
    expect(plan.error.value).toBeNull();
  });

  it("reads nothing for an order that can no longer be shipped", async () => {
    const { plan } = mountPlan({ active: false });
    await flushPromises();

    expect(mocks.get).not.toHaveBeenCalled();
    expect(plan.picking.value).toBeNull();
  });

  it("reads the plan again when the version of the order changes and drops it when the order leaves the status", async () => {
    mocks.get.mockResolvedValue({ data: { lines: LINES }, response: { status: 200 } });
    const { plan, version, active } = mountPlan();
    await flushPromises();

    version.value = 3;
    await flushPromises();
    expect(mocks.get).toHaveBeenCalledTimes(2);

    active.value = false;
    await flushPromises();
    expect(plan.picking.value).toBeNull();
  });

  it.each([
    [{ data: undefined, response: { status: 404 } }, "Zamówienie nie ma już aktywnej rezerwacji. Odśwież zamówienie."],
    [{ data: undefined, response: { status: 503 } }, "Nie udało się pobrać planu kompletacji (HTTP 503)."],
  ])("shows a refusal as an error with no plan (%#)", async (answer, message) => {
    mocks.get.mockResolvedValue(answer);

    const { plan } = mountPlan();
    await flushPromises();

    expect(plan.error.value).toBe(message);
    expect(plan.picking.value).toBeNull();
  });

  it("shows a network failure as an error and reads again on reload", async () => {
    mocks.get.mockRejectedValueOnce(new TypeError("fetch failed")).mockResolvedValueOnce({ data: { lines: LINES }, response: { status: 200 } });
    const { plan } = mountPlan();
    await flushPromises();
    expect(plan.error.value).toBe("Nie udało się pobrać planu kompletacji. Sprawdź połączenie z API.");

    await plan.reload();

    expect(plan.error.value).toBeNull();
    expect(plan.lines.value).toEqual(LINES);
  });

  it("keeps only the answer of the latest read", async () => {
    let answerFirst!: (value: unknown) => void;
    mocks.get
      .mockReturnValueOnce(new Promise((resolve) => (answerFirst = resolve)))
      .mockResolvedValueOnce({ data: { lines: [LINES[1]] }, response: { status: 200 } });
    const { plan, version } = mountPlan();
    version.value = 3;
    await flushPromises();

    answerFirst({ data: { lines: LINES }, response: { status: 200 } });
    await flushPromises();

    expect(plan.lines.value).toEqual([LINES[1]]);
  });
});
