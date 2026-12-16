import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import ProfileView from "@/views/ProfileView.vue";
import { staffWith } from "./staffAccess";

const api = vi.hoisted(() => ({ POST: vi.fn(), DELETE: vi.fn() }));
const signinRedirect = vi.hoisted(() => vi.fn());
vi.mock("@/api/client", () => ({ getApiClient: () => api }));
vi.mock("@/auth/userManager", () => ({ getUserManager: () => ({ signinRedirect }) }));
vi.mock("vue-sonner", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const STAFF: StaffMe = { ...staffWith(["warehouse"], { username: "jan.admin" }), name: "Jan Kowalski", email: "jan@example.com", avatar: null };
const AVATAR = { url: "https://img/a", url2x: "https://img/a2" };
let wrapper: VueWrapper | undefined;

async function mountProfile() {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: "/", name: "dashboard", component: { template: "<div />" } }] });
  await router.push("/");
  setActivePinia(createPinia());
  useAuthStore().staff = { ...STAFF };
  wrapper = mount(ProfileView, { global: { plugins: [router] }, attachTo: document.body });
  return wrapper;
}

async function choose(view: VueWrapper, file: File): Promise<void> {
  const input = view.get("[data-testid=avatar-file]");
  Object.defineProperty(input.element, "files", { value: [file], configurable: true });
  await input.trigger("change");
  await flushPromises();
}

describe("ProfileView", () => {
  beforeEach(() => {
    api.POST.mockReset();
    api.DELETE.mockReset();
    signinRedirect.mockReset().mockResolvedValue(undefined);
  });

  afterEach(() => {
    wrapper?.unmount();
    document.body.innerHTML = "";
  });

  it("shows the name, the e-mail, the Polish roles and the default graphic avatar", async () => {
    const view = await mountProfile();
    expect(view.get("[data-testid=profile-name]").text()).toBe("Jan Kowalski");
    expect(view.get("[data-testid=profile-email]").text()).toBe("jan@example.com");
    expect(view.get("[data-testid=profile-roles]").text()).toBe("Magazyn");
    expect(view.find("[data-testid=avatar-default]").exists()).toBe(true);
  });

  it("uploads the photo as multipart and shows it", async () => {
    api.POST.mockResolvedValue({ data: AVATAR, response: { status: 200 } });
    const view = await mountProfile();

    await choose(view, new File(["x"], "me.png", { type: "image/png" }));

    const [path, options] = api.POST.mock.calls[0]!;
    expect(path).toBe("/api/v1/admin/profile/avatar");
    expect((options.bodySerializer(options.body) as FormData).get("file")).toBeInstanceOf(File);
    expect(view.get("[data-testid=avatar-photo]").attributes("src")).toBe(AVATAR.url);
  });

  it("shows the Polish detail of a refused photo", async () => {
    api.POST.mockResolvedValue({ error: { detail: "Plik jest za duży (najwyżej 10 MB)." }, response: { status: 422 } });
    const view = await mountProfile();

    await choose(view, new File(["x"], "big.png", { type: "image/png" }));

    expect(view.get("[data-testid=avatar-error]").text()).toBe("Plik jest za duży (najwyżej 10 MB).");
    expect(view.find("[data-testid=avatar-default]").exists()).toBe(true);
  });

  it("removes the photo back to the default avatar", async () => {
    api.POST.mockResolvedValue({ data: AVATAR, response: { status: 200 } });
    api.DELETE.mockResolvedValue({ response: { ok: true } });
    const view = await mountProfile();
    await choose(view, new File(["x"], "me.png", { type: "image/png" }));

    await view.get("[data-testid=avatar-remove]").trigger("click");
    await flushPromises();

    expect(api.DELETE).toHaveBeenCalledWith("/api/v1/admin/profile/avatar");
    expect(view.find("[data-testid=avatar-default]").exists()).toBe(true);
  });

  it.each([
    ["change-password", "UPDATE_PASSWORD"],
    ["configure-totp", "CONFIGURE_TOTP"],
  ])("%s goes to the Keycloak action %s and back to the profile", async (button, action) => {
    const view = await mountProfile();
    await view.get(`[data-testid=${button}]`).trigger("click");
    expect(signinRedirect).toHaveBeenCalledWith({ extraQueryParams: { kc_action: action }, state: { returnTo: "/profile" } });
  });
});
