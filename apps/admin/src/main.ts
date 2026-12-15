import "@/styles/tokens.css";
import { createPinia } from "pinia";
import { createApp } from "vue";
import App from "@/App.vue";
import { setForbiddenListener } from "@/api/client";
import { initSentry } from "@/observability";
import { createAppRouter } from "@/router";
import { useAuthStore } from "@/stores/auth";

const app = createApp(App);
const router = createAppRouter();
// Before the router is installed, so that the SDK sees the first navigation; without a DSN it does nothing.
initSentry(app, router);
app.use(createPinia()).use(router);
// A 403 may mean that the permissions changed since /me was read: the store reads them again and the menu follows.
setForbiddenListener(() => void useAuthStore().refreshAfterForbidden());
app.mount("#app");
