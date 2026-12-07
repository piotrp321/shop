import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import { OPERATION_UNAVAILABLE, OPERATION_UNKNOWN } from "@/staff/messages";
import { useAuthStore } from "@/stores/auth";
import StaffMemberView from "@/views/StaffMemberView.vue";
import { answer, dialogButton, type StaffAccount, staffAccount } from "./staffSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), delete: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, PUT: mocks.put, DELETE: mocks.delete, POST: mocks.post }) }));

const OTHER = staffAccount();
const SELF_ID = "0a7c4e21-6b0e-4c1a-9a43-2f0c4b0e8d22";

async function mountView(account: StaffAccount | number = OTHER) {
  mocks.get.mockResolvedValue(answer(account));
  const pinia = createPinia();
  setActivePinia(pinia);
  const auth = useAuthStore();
  auth.staff = { id: SELF_ID, username: "admin", roles: ["admin"] };
  const logout = vi.spyOn(auth, "logout").mockResolvedValue(undefined);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/staff", name: "staff", component: empty },
      { path: "/staff/:staffId", name: "staff-member", component: StaffMemberView },
    ],
  });
  await router.push(`/staff/${typeof account === "number" ? OTHER.id : account.id}`);
  const wrapper = mount(StaffMemberView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { logout });
}

const page = () => new DOMWrapper(document.body);
const dialog = () => document.querySelector<HTMLElement>("[role=alertdialog]");

describe("StaffMemberView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  const text = (id: string) => wrapper!.get(`[data-testid=${id}]`).text().replace(/\s+/g, " ");
  const totpState = () => wrapper!.findAll("[data-testid=totp-state] > *").map((badge) => badge.text());

  beforeEach(() => {
    for (const mock of Object.values(mocks)) {
      mock.mockReset();
    }
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    successToast.mockRestore();
    document.body.innerHTML = "";
  });

  it("shows the account and its TOTP as the API sent them", async () => {
    wrapper = await mountView(staffAccount({ roles: ["support", "warehouse"], enabled: false, testAccount: true, totpExempt: true, totpConfigured: false }));

    expect(wrapper.get("h1").text()).toBe("anna.nowak");
    expect(text("account-name")).toBe("Anna Nowak");
    expect(text("account-email")).toBe("anna.nowak@example.com");
    expect(text("account-enabled")).toBe("Nie");
    expect(text("account-roles")).toBe("Obsługa klienta, Magazyn");
    expect(text("badge-test")).toBe("Konto testowe");
    expect(text("badge-disabled")).toBe("Nieaktywne");
    expect(totpState()).toEqual(["TOTP nieskonfigurowane", "Zwolniony z TOTP"]);
    expect(wrapper.find("[data-testid=revoke-exemption]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=grant-exemption]").exists()).toBe(false);
    // Nothing to reset without a TOTP credential.
    expect(wrapper.find("[data-testid=reset-totp]").exists()).toBe(false);
  });

  it("grants the exemption after the confirmation, shows the account from the answer and keeps the session", async () => {
    wrapper = await mountView();
    mocks.put.mockResolvedValue(answer(staffAccount({ totpExempt: true })));

    await wrapper.get("[data-testid=grant-exemption]").trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).toContain("Zwolnić anna.nowak z TOTP?");
    expect(mocks.put).not.toHaveBeenCalled();
    dialogButton("Zwolnij z TOTP").click();
    await flushPromises();

    expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/staff/{id}/totp-exemption", { params: { path: { id: OTHER.id } } });
    expect(dialog()).toBeNull();
    expect(totpState()).toEqual(["TOTP skonfigurowane", "Zwolniony z TOTP"]);
    expect(successToast).toHaveBeenCalledWith("Pracownik jest zwolniony z TOTP.");
    expect(wrapper.logout).not.toHaveBeenCalled();
  });

  it("resets the TOTP of another account without ending the own session", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(answer(staffAccount({ totpConfigured: false })));

    await wrapper.get("[data-testid=reset-totp]").trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).not.toContain("To Twoje konto");
    dialogButton("Resetuj TOTP").click();
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/staff/{id}/totp-reset", { params: { path: { id: OTHER.id } } });
    expect(wrapper.find("[data-testid=reset-totp]").exists()).toBe(false);
    expect(wrapper.logout).not.toHaveBeenCalled();
  });

  it.each([
    ["revoke-exemption", "Przywróć obowiązek TOTP", "delete"],
    ["reset-totp", "Resetuj TOTP", "post"],
  ] as const)("on the own account, %s warns that the session ends and then logs out", async (testid, label, method) => {
    wrapper = await mountView(staffAccount({ id: SELF_ID, username: "admin", totpExempt: true }));
    mocks[method].mockResolvedValue(answer(staffAccount({ id: SELF_ID, username: "admin" })));

    await wrapper.get(`[data-testid=${testid}]`).trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).toContain("To Twoje konto: bieżąca sesja też się zakończy");
    dialogButton(label).click();
    await flushPromises();

    expect(wrapper.logout).toHaveBeenCalledOnce();
  });

  it("does not log out after the own exemption is granted: the sessions go on", async () => {
    wrapper = await mountView(staffAccount({ id: SELF_ID, username: "admin" }));
    mocks.put.mockResolvedValue(answer(staffAccount({ id: SELF_ID, username: "admin", totpExempt: true })));

    await wrapper.get("[data-testid=grant-exemption]").trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).not.toContain("To Twoje konto");
    dialogButton("Zwolnij z TOTP").click();
    await flushPromises();

    expect(wrapper.logout).not.toHaveBeenCalled();
  });

  it.each([
    ["a 503", () => mocks.delete.mockResolvedValue(answer(503)), OPERATION_UNAVAILABLE],
    ["no answer", () => mocks.delete.mockRejectedValue(new TypeError("Failed to fetch")), OPERATION_UNKNOWN],
  ])("keeps the dialog open with the message after %s and loads the account again", async (_case, fail, message) => {
    wrapper = await mountView(staffAccount({ totpExempt: true }));
    fail();
    mocks.get.mockClear();

    await wrapper.get("[data-testid=revoke-exemption]").trigger("click");
    await flushPromises();
    dialogButton("Przywróć obowiązek TOTP").click();
    await flushPromises();

    expect(page().get("[role=alertdialog] [role=alert]").text()).toBe(message);
    expect(mocks.get).toHaveBeenCalledOnce();
    expect(wrapper.logout).not.toHaveBeenCalled();
    expect(successToast).not.toHaveBeenCalled();
  });

  it("says that the account is not found on a 404, with a link to the list", async () => {
    wrapper = await mountView(404);

    expect(wrapper.get("h1").text()).toBe("Nie znaleziono pracownika");
    expect(wrapper.get("[data-testid=to-list]").attributes("href")).toBe("/staff");
  });

  it("offers no retry on a 403", async () => {
    wrapper = await mountView(403);

    expect(text("staff-member-error")).toBe("Nie masz dostępu do pracowników i ustawień logowania.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
  });
});
