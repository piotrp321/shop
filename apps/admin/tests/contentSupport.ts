import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { createMemoryHistory, createRouter, RouterView } from "vue-router";
import { type StaffMe, useAuthStore } from "@/stores/auth";

/** The shapes of the answers the content screens read, as the API sends them. */
export const variants = { webp: [{ width: 320, url: "https://img.example.com/a-320.webp" }] };

export function violations(...items: [string, string][]) {
  return {
    data: undefined,
    error: { status: 422, violations: items.map(([propertyPath, title]) => ({ propertyPath, title })) },
    response: { status: 422 },
  };
}

export function conflict(detail: string) {
  return { data: undefined, error: { type: "about:blank", title: "Conflict", status: 409, detail }, response: { status: 409 } };
}

const empty = { template: "<div />" };

/** Mounts `view` on `path` with the routes of the content screens (list pages are empty stubs). */
export async function mountContent(view: object, path: string, routePath: string, routeName: string, roles: StaffMe["roles"] = ["marketing"]) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = { id: "u1", username: "anna", roles };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/content/banners", name: "content-banners", component: empty },
      { path: "/content/home-sections", name: "content-sections", component: empty },
      { path: "/content/pages", name: "content-pages", component: empty },
      { path: "/content/banners/new", name: "content-banner-new", component: empty },
      { path: "/content/home-sections/new", name: "content-section-new", component: empty },
      { path: routePath, name: routeName, component: view },
    ],
  });
  await router.push(path);
  const wrapper = mount({ components: { RouterView }, template: "<RouterView />" }, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return { wrapper, router };
}
