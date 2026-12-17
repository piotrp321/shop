import { enableAutoUnmount, mount } from "@vue/test-utils";
import { afterEach, describe, expect, it } from "vitest";
import { defineComponent, h } from "vue";
import { createMemoryHistory, createRouter } from "vue-router";
import { useAccessDenied, useNotFound } from "@/layout/useAccessDenied";

const router = createRouter({ history: createMemoryHistory(), routes: [{ path: "/:any(.*)*", component: { render: () => null } }] });
enableAutoUnmount(afterEach);
const withRouter = () => ({ global: { plugins: [router] } });

const Probe = defineComponent({
  setup() {
    const denied = useAccessDenied();
    return () => h("p", { "data-denied": String(denied.value) });
  },
});

describe("useAccessDenied", () => {
  afterEach(() => window.history.replaceState(null, ""));

  it("is true when the history entry was marked by the route guard, and keeps the other state of the entry", () => {
    window.history.replaceState({ position: 3, denied: true }, "");

    const wrapper = mount(Probe, withRouter());

    expect(wrapper.get("p").attributes("data-denied")).toBe("true");
    expect(window.history.state.position).toBe(3);
    wrapper.unmount();
  });

  it("is false once the entry was shown: a reload keeps history.state, so the mark must not stay", () => {
    window.history.replaceState({ position: 3, denied: true }, "");
    mount(Probe, withRouter()).unmount();

    expect(window.history.state.denied).toBe(false);
    const reloaded = mount(Probe, withRouter());

    expect(reloaded.get("p").attributes("data-denied")).toBe("false");
    reloaded.unmount();
  });

  it.each([[null], [{}], [{ denied: "yes" }]])("is false for the state %j", (state) => {
    window.history.replaceState(state, "");

    const wrapper = mount(Probe, withRouter());

    expect(wrapper.get("p").attributes("data-denied")).toBe("false");
    wrapper.unmount();
  });
});

describe("useNotFound", () => {
  afterEach(() => window.history.replaceState(null, ""));

  const NotFoundProbe = defineComponent({
    setup() {
      const notFound = useNotFound();
      return () => h("p", { "data-not-found": String(notFound.value) });
    },
  });

  it("is true once for an entry marked by the router, then cleared", () => {
    window.history.replaceState({ notFound: true }, "");
    const first = mount(NotFoundProbe, withRouter());
    expect(first.get("p").attributes("data-not-found")).toBe("true");
    first.unmount();

    expect(window.history.state.notFound).toBe(false);
    expect(mount(NotFoundProbe, withRouter()).get("p").attributes("data-not-found")).toBe("false");
  });

  it("is not set by the mark of a denied page", () => {
    window.history.replaceState({ denied: true }, "");

    expect(mount(NotFoundProbe, withRouter()).get("p").attributes("data-not-found")).toBe("false");
  });

  it("reads the mark again after a later navigation, when the screen is already open", async () => {
    const wrapper = mount(NotFoundProbe, withRouter());
    await router.isReady();
    expect(wrapper.get("p").attributes("data-not-found")).toBe("false");

    await router.push("/elsewhere");
    window.history.replaceState({ ...window.history.state, notFound: true }, "");
    await router.push("/again");
    await wrapper.vm.$nextTick();

    // The memory history of the test does not write history.state; the mark set before the last navigation stays.
    expect(wrapper.get("p").attributes("data-not-found")).toBe("true");
    expect(window.history.state.notFound).toBe(false);
    wrapper.unmount();
  });
});
