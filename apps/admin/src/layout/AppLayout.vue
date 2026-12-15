<script setup lang="ts">
import { useLocalStorage, useMediaQuery } from "@vueuse/core";
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { RouterView } from "vue-router";
import BrandMark from "@/components/BrandMark.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Toaster } from "@/components/ui/sonner";
import { readUrl } from "@/config";
import { useIdleLogout } from "@/composables/useIdleLogout";
import { hasAccess } from "@/auth/permissions";
import { useAuthStore } from "@/stores/auth";
import AppMenu from "./AppMenu.vue";
import AppTopbar from "./AppTopbar.vue";
import { usePageFocus } from "./usePageFocus";
import SidebarToggle from "./SidebarToggle.vue";

const IDLE_TIMEOUT_MS = 15 * 60 * 1000;
// The toasts stand at the top right, under the topbar (64 px, `h-16` of `AppTopbar`) and a gap of 12 px: far from the
// save bar at the bottom, and never over the topbar. Below 640 px they take the width of the screen with a 16 px margin:
// vue-sonner does that only up to 600 px (its own media query), so the classes of `TOAST_NARROW` do the rest. They are on the
// list (`ol`) of the toasts and are important (`!`), because the stylesheet of vue-sonner is not in a layer and would win;
// `*:w-full!` is the width of the toasts themselves (`--width` is set inline, 356 px).
const TOAST_TOP = "calc(4rem + 0.75rem)";
const TOAST_NARROW = "max-sm:right-4! max-sm:left-4! max-sm:w-auto! max-sm:*:w-full!";
const TOAST_OFFSET = { top: TOAST_TOP, right: "1rem" };
const TOAST_MOBILE_OFFSET = { top: TOAST_TOP, right: "1rem", left: "1rem" };

const auth = useAuthStore();
const storeUrl = readUrl("VITE_STORE_URL");
const year = new Date().getFullYear();
let idle: { stop(): void } | undefined;

/**
 * An account of the panel without any permission (docs/features/staff-rbac/spec.md, „Semantyka”): the API answers it only
 * on /me and its own avatar and notifications, so instead of the menu and the page the shell says that the account has no
 * access; the topbar with „Wyloguj” stays. Unknown until /me is read: a member whose /me cannot be read sees the panel as before.
 */
const noStaffRole = computed(() => auth.staff !== null && !hasAccess(auth.staff));

const main = ref<HTMLElement | null>(null);
const noRoleHeading = ref<HTMLElement | null>(null);
const topbar = ref<InstanceType<typeof AppTopbar> | null>(null);
const drawerOpen = ref(false);
const pageFocus = usePageFocus(main);
watch(drawerOpen, (open) => {
  if (open) {
    pageFocus.resetChoice();
  }
});

// The page the member was on is gone with the message: a focus that was in it (on <body> now) or on <main> moves to the
// heading of the message; a focus elsewhere, e.g. in the topbar, stays.
async function focusNoRoleHeading() {
  drawerOpen.value = false;
  await nextTick();
  const active = document.activeElement;
  if (active === null || active === document.body || active === main.value) {
    noRoleHeading.value?.focus();
  }
}

watch(noStaffRole, (none) => {
  if (none) {
    void focusNoRoleHeading();
  }
});

/**
 * The sidebar from 1024 px is pinned open or collapsed to icons (docs/features/admin-design/spec.md, „Sidebar zwijany”);
 * the choice of the staff member is kept in the browser. Collapsed, the pointer over it or a keyboard focus in it opens it
 * over the content (the content keeps its place); a focus left by a click (a chosen item) does not hold it open.
 */
const sidebarState = useLocalStorage<"expanded" | "collapsed">("admin.sidebar", "expanded");
const collapsed = computed(() => sidebarState.value === "collapsed");
const pointerIn = ref(false);
const keyboardIn = ref(false);
const compact = computed(() => collapsed.value && !pointerIn.value && !keyboardIn.value);
function toggleSidebar() {
  sidebarState.value = collapsed.value ? "expanded" : "collapsed";
}
function sidebarFocusIn(event: FocusEvent) {
  keyboardIn.value = event.target instanceof Element && event.target.matches(":focus-visible");
}
function sidebarFocusOut(event: FocusEvent) {
  if (!(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node | null)) {
    keyboardIn.value = false;
  }
}

// The sidebar is fixed from 1024 px; a drawer left open when the window grows would hide nothing but duplicate the menu.
const wide = useMediaQuery("(min-width: 1024px)");
watch(wide, (isWide) => {
  if (isWide) {
    drawerOpen.value = false;
  }
});

function startIdleLogout() {
  idle = useIdleLogout({ timeoutMs: IDLE_TIMEOUT_MS, onIdle: signOutIdleUser });
}

async function signOutIdleUser() {
  await auth.logout();
  // useIdleLogout stops itself once it fires. If the sign-out failed the user stays here, so arm it again.
  if (auth.logoutFailed) {
    startIdleLogout();
  }
}

/** The link „Przejdź do treści”: the focus goes to <main>, without changing the address. */
function skipToContent() {
  main.value?.focus();
}

/** An item of the drawer was chosen: the drawer closes, and a change of page it caused takes the focus (usePageFocus). */
function chooseInDrawer() {
  pageFocus.choseInDrawer();
  drawerOpen.value = false;
}

/**
 * The drawer has no trigger inside it, so Reka does not know where to return the focus: it goes back to „Menu”. Unless
 * the chosen item opened another page: the focus is then on its H1, and „Menu” would take it from there.
 */
function returnFocusToMenuButton(event: Event) {
  event.preventDefault();
  if (!pageFocus.takenByChoice()) {
    topbar.value?.focusMenuButton();
  }
}

onMounted(() => {
  startIdleLogout();
  // The guard of a route (a deep link to /orders, /system, …) may have read /me before the layout was created: the watcher
  // above then never sees the change, so the heading takes the free focus here.
  if (noStaffRole.value) {
    void focusNoRoleHeading();
  }
  // A guard of the route (/orders, /system, …) may have loaded /me already: the staff member is then not read a second time.
  if (auth.staff === null) {
    void auth.load();
  }
});

onBeforeUnmount(() => idle?.stop());
</script>

<template>
  <div class="min-h-screen bg-background text-foreground lg:flex">
    <a
      href="#main"
      class="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50 focus:rounded-md focus:bg-card focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-foreground focus:shadow-lg"
      @click.prevent="skipToContent"
    >
      Przejdź do treści
    </a>

    <!-- The place of the sidebar in the layout; the sidebar itself is fixed, so that, collapsed, it opens over the content. -->
    <div
      :class="['hidden shrink-0 lg:block', collapsed ? 'w-18.75' : 'w-61']"
      data-testid="sidebar-space"
    >
      <aside
        data-surface="sidebar"
        data-testid="sidebar"
        :data-state="compact ? 'collapsed' : 'expanded'"
        :class="['fixed inset-y-0 left-0 z-40 flex flex-col bg-sidebar transition-[width]', compact ? 'w-18.75' : 'w-61', collapsed && !compact && 'shadow-lg']"
        @mouseenter="pointerIn = true"
        @mouseleave="pointerIn = false"
        @focusin="sidebarFocusIn"
        @focusout="sidebarFocusOut"
      >
        <div :class="['flex h-16 shrink-0 items-center', compact ? 'justify-center px-2' : 'justify-between gap-3 pr-5 pl-6']">
          <BrandMark
            inverted
            :compact="compact"
          />
          <SidebarToggle
            v-if="!compact"
            :collapsed="collapsed"
            @toggle="toggleSidebar"
          />
        </div>
        <div
          v-if="!noStaffRole"
          class="min-h-0 flex-1 overflow-x-hidden overflow-y-auto"
        >
          <AppMenu :compact="compact" />
        </div>
      </aside>
    </div>

    <Sheet
      v-if="!noStaffRole"
      v-model:open="drawerOpen"
    >
      <SheetContent
        side="left"
        data-surface="sidebar"
        class="w-61 max-w-[85vw] gap-0 border-sidebar-border bg-sidebar p-0 sm:max-w-61"
        close-class="text-sidebar-foreground hover:text-sidebar-active"
        @close-auto-focus="returnFocusToMenuButton"
      >
        <SheetHeader class="sr-only">
          <SheetTitle>Menu</SheetTitle>
          <SheetDescription>Menu główne panelu administracyjnego</SheetDescription>
        </SheetHeader>
        <div class="flex h-16 shrink-0 items-center px-6">
          <BrandMark inverted />
        </div>
        <div class="min-h-0 flex-1 overflow-y-auto">
          <AppMenu @navigate="chooseInDrawer" />
        </div>
      </SheetContent>
    </Sheet>

    <div class="flex min-w-0 flex-1 flex-col">
      <AppTopbar
        ref="topbar"
        :menu="!noStaffRole"
        @open-menu="drawerOpen = true"
      />
      <main
        id="main"
        ref="main"
        tabindex="-1"
        class="flex flex-1 flex-col gap-3 px-4 pt-3 pb-5 focus:outline-none"
      >
        <Alert
          v-if="auth.error"
          data-testid="staff-error"
          variant="destructive"
        >
          <AlertDescription>{{ auth.error }}</AlertDescription>
        </Alert>
        <template v-if="noStaffRole">
          <h1
            ref="noRoleHeading"
            tabindex="-1"
            class="rounded-lg bg-page-title px-3 py-2 text-base font-bold text-foreground focus:outline-none"
          >
            Brak dostępu do panelu
          </h1>
          <Alert
            data-testid="no-staff-role"
            class="max-w-2xl border-status-danger text-status-danger *:data-[slot=alert-description]:text-status-danger"
          >
            <AlertDescription>Twoje konto nie ma uprawnień w panelu. Skontaktuj się z administratorem.</AlertDescription>
          </Alert>
        </template>
        <RouterView v-else />
      </main>
      <footer class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 px-4 py-4 text-xs text-muted-foreground">
        <p>© {{ year }} Worf · Panel administracyjny</p>
        <a
          :href="storeUrl"
          target="_blank"
          rel="noopener"
          class="rounded-sm font-semibold text-interface underline-offset-4 hover:underline"
          aria-label="Sklep (otwiera się w nowej karcie)"
        >Sklep</a>
      </footer>
    </div>

    <Toaster
      position="top-right"
      :class="TOAST_NARROW"
      :duration="5000"
      :offset="TOAST_OFFSET"
      :mobile-offset="TOAST_MOBILE_OFFSET"
    />
  </div>
</template>
