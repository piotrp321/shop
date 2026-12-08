import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import { POLICY_UNKNOWN_MESSAGE } from "@/staff/useLoginSettings";
import { KEYCLOAK_UNAVAILABLE, OPERATION_UNAVAILABLE } from "@/staff/messages";
import { useAuthStore } from "@/stores/auth";
import LoginSettingsView from "@/views/LoginSettingsView.vue";
import { answer, dialogButton } from "./staffSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, PUT: mocks.put }) }));

const SETTINGS = "/api/v1/admin/settings/login";
const UNKNOWN = { type: "tag:piotrp321.github.io,2026:shop/problems/login-policy-unknown", title: "Service Unavailable", status: 503 };

async function mountView() {
  const pinia = createPinia();
  setActivePinia(pinia);
  const logout = vi.spyOn(useAuthStore(), "logout").mockResolvedValue(undefined);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/settings/login", name: "login-settings", component: LoginSettingsView },
    ],
  });
  await router.push("/settings/login");
  const wrapper = mount(LoginSettingsView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { logout });
}

const page = () => new DOMWrapper(document.body);
const dialog = () => document.querySelector<HTMLElement>("[role=alertdialog]");

describe("LoginSettingsView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  const toggle = () => wrapper!.get("[role=switch]");
  const checked = () => toggle().attributes("aria-checked");

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.put.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    successToast.mockRestore();
    document.body.innerHTML = "";
  });

  it("shows the state of the API in a labelled switch, which a click does not change before the confirmation", async () => {
    mocks.get.mockResolvedValue(answer({ totpRequired: true }));
    wrapper = await mountView();

    expect(checked()).toBe("true");
    expect(page().get(`label[for="${toggle().attributes("id")}"]`).text()).toBe("Wymagaj TOTP od wszystkich pracowników");
    await toggle().trigger("click");
    await flushPromises();

    expect(dialog()!.textContent).toContain("Przestać wymagać TOTP?");
    expect(checked()).toBe("true");
    expect(mocks.put).not.toHaveBeenCalled();
    dialogButton("Wróć").click();
    await flushPromises();
    expect(checked()).toBe("true");
  });

  it("stops requiring TOTP after the confirmation, without logging out", async () => {
    mocks.get.mockResolvedValue(answer({ totpRequired: true }));
    mocks.put.mockResolvedValue(answer({ totpRequired: false }));
    wrapper = await mountView();

    await toggle().trigger("click");
    await flushPromises();
    dialogButton("Przestań wymagać TOTP").click();
    await flushPromises();

    expect(mocks.put).toHaveBeenCalledWith(SETTINGS, { body: { totpRequired: false } });
    expect(checked()).toBe("false");
    expect(dialog()).toBeNull();
    expect(successToast).toHaveBeenCalledWith("TOTP nie jest już wymagane.");
    expect(wrapper.logout).not.toHaveBeenCalled();
  });

  it("warns that everyone is logged out when TOTP is required, and leads to the login after it", async () => {
    mocks.get.mockResolvedValue(answer({ totpRequired: false }));
    mocks.put.mockResolvedValue(answer({ totpRequired: true }));
    wrapper = await mountView();

    await toggle().trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).toContain("Wszyscy pracownicy zostaną wylogowani, także Ty w tej sesji.");
    dialogButton("Wymagaj TOTP").click();
    await flushPromises();

    expect(mocks.put).toHaveBeenCalledWith(SETTINGS, { body: { totpRequired: true } });
    expect(wrapper.logout).toHaveBeenCalledOnce();
  });

  it("keeps the dialog open with the message after a failed change and shows the state the API reads again", async () => {
    mocks.get.mockResolvedValueOnce(answer({ totpRequired: false })).mockResolvedValueOnce(answer({ totpRequired: true }));
    mocks.put.mockResolvedValue(answer(503));
    wrapper = await mountView();

    await toggle().trigger("click");
    await flushPromises();
    dialogButton("Wymagaj TOTP").click();
    await flushPromises();

    expect(page().get("[role=alertdialog] [role=alert]").text()).toBe(OPERATION_UNAVAILABLE);
    expect(mocks.get).toHaveBeenCalledTimes(2);
    expect(checked()).toBe("true");
    expect(wrapper.logout).not.toHaveBeenCalled();
  });

  it.each([
    ["Keycloak does not answer", answer(503), KEYCLOAK_UNAVAILABLE],
    ["the login flow is not the expected one", answer(503, 200, UNKNOWN), POLICY_UNKNOWN_MESSAGE],
  ])("shows an error with a retry instead of the switch when %s", async (_case, response, message) => {
    mocks.get.mockResolvedValue(response);
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=settings-error]").text()).toContain(message);
    expect(wrapper.find("[role=switch]").exists()).toBe(false);

    mocks.get.mockResolvedValue(answer({ totpRequired: true }));
    await wrapper.get("[data-testid=retry]").trigger("click");
    await flushPromises();
    expect(checked()).toBe("true");
    expect(wrapper.find("[data-testid=settings-error]").exists()).toBe(false);
  });

  it("offers no retry on a 403", async () => {
    mocks.get.mockResolvedValue(answer(403));
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=settings-error]").text()).toBe("Nie masz dostępu do pracowników i ustawień logowania.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
  });
});
