<script setup lang="ts">
import { useFullscreen, useWindowScroll } from "@vueuse/core";
import { ChevronDown, CircleUser, LogOut, Maximize, Menu, Minimize, Moon, Search, Store, Sun, SunMoon } from "lucide-vue-next";
import { computed, ref } from "vue";
import { RouterLink, useRouter } from "vue-router";
import { Button } from "@/components/ui/button";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from "@/components/ui/tooltip";
import { Input } from "@/components/ui/input";
import { useTheme } from "@/composables/useTheme";
import { readUrl } from "@/config";
import { useAuthStore } from "@/stores/auth";
import NotificationBell from "@/notifications/NotificationBell.vue";
import StaffAvatar from "@/profile/StaffAvatar.vue";
import { hasAccess } from "@/auth/permissions";
import { roleSummary } from "./account";

/** `menu`: whether there is a menu to open below 1024 px (an account without a staff role has none). */
const { menu = true } = defineProps<{ menu?: boolean }>();
const emit = defineEmits<{ "open-menu": [] }>();

/** The phrase of the product search: 2 to 100 characters once trimmed, counted in code points like the API does. */
const MIN_LENGTH = 2;
const MAX_LENGTH = 100;
const HINT = "Wpisz od 2 do 100 znaków.";
const HINT_ID = "topbar-search-hint";

const auth = useAuthStore();
const router = useRouter();
const storeUrl = readUrl("VITE_STORE_URL");

const phrase = ref("");
const hinted = ref(false);
const menuButton = ref<InstanceType<typeof Button> | null>(null);

/** The topbar is flat at the top of the page and gets a thin shadow once the page scrolls (Paces `topbar-active`). */
const { y: scrollY } = useWindowScroll();
const scrolled = computed(() => scrollY.value > 0);

const theme = useTheme();
const THEMES = [
  { value: "light", label: "Jasny", icon: Sun },
  { value: "dark", label: "Ciemny", icon: Moon },
  { value: "auto", label: "Systemowy", icon: SunMoon },
] as const;
const themeIcon = computed(() => THEMES.find((choice) => choice.value === theme.value)?.icon ?? SunMoon);

const fullscreen = useFullscreen();

/** A round icon button of the topbar: 32 px, the grey of Paces, the primary colour on hover. */
const ICON_BUTTON = "flex size-8 items-center justify-center rounded-full text-topbar-item transition-colors hover:text-interface";

/** The first role and „+N”, every name on hover and in the open menu (D11); no switching of roles (D6). */
const roles = computed(() => (auth.staff === null ? null : roleSummary(auth.staff)));
const access = computed(() => hasAccess(auth.staff));

/** Control characters and line or paragraph separators count as spaces, like the white space that `trim` removes. */
function normalized(text: string): string {
  return text.replace(/[\p{Cc}\p{Zl}\p{Zp}]/gu, " ").trim();
}

function search() {
  const term = normalized(phrase.value);
  if (term === "") {
    hinted.value = false;
    return;
  }
  const length = [...term].length;
  if (length < MIN_LENGTH || length > MAX_LENGTH) {
    hinted.value = true;
    return;
  }
  hinted.value = false;
  void router.push({ name: "products", query: { q: term } });
}

defineExpose({ focusMenuButton: () => (menuButton.value?.$el as HTMLElement | undefined)?.focus() });
</script>

<template>
  <!-- The topbar of Paces Minimal (docs/features/admin-design/spec.md, „Topbar”): flat, with a shadow after a scroll. -->
  <header
    data-testid="topbar"
    :data-scrolled="scrolled || undefined"
    :class="['sticky top-0 z-30 flex h-16.25 shrink-0 items-center gap-2 bg-topbar px-3 transition-shadow sm:gap-3 sm:px-4 lg:px-5', scrolled && 'shadow-topbar']"
  >
    <Button
      v-if="menu"
      ref="menuButton"
      size="icon"
      class="rounded-full lg:hidden"
      aria-label="Menu"
      @click="emit('open-menu')"
    >
      <Menu aria-hidden="true" />
    </Button>

    <form
      role="search"
      class="relative min-w-0 flex-1 sm:w-57.5 sm:flex-none"
      @submit.prevent="search"
    >
      <Search
        class="pointer-events-none absolute top-1/2 left-2.5 size-4.5 sm:left-3 -translate-y-1/2 text-topbar-item/50"
        aria-hidden="true"
      />
      <Input
        v-model="phrase"
        type="search"
        class="rounded-full border-search-border bg-search pr-2 pl-9 text-topbar-item sm:pr-3 sm:pl-10 placeholder:text-topbar-item/50 hover:border-search-border"
        placeholder="Szukaj…"
        aria-label="Szukaj produktu"
        :aria-describedby="hinted ? HINT_ID : undefined"
        @input="hinted = false"
      />
      <!-- The region is always there, so the hint is announced when its text appears. -->
      <p
        :id="HINT_ID"
        role="status"
        :class="hinted ? 'absolute top-full left-0 z-10 mt-1 w-max max-w-[calc(100vw-2rem)] rounded-md border bg-card px-3 py-1.5 text-xs font-semibold text-status-danger shadow-md' : 'sr-only'"
      >
        {{ hinted ? HINT : "" }}
      </p>
    </form>

    <div class="ml-auto flex items-center gap-1.5 sm:gap-2.5">
      <NotificationBell
        v-if="access"
        :button-class="ICON_BUTTON"
      />
      <TooltipProvider>
        <DropdownMenu :modal="false">
          <DropdownMenuTrigger
            data-testid="theme"
            aria-label="Motyw"
            :class="ICON_BUTTON"
          >
            <component
              :is="themeIcon"
              class="size-5.5"
              aria-hidden="true"
            />
          </DropdownMenuTrigger>
          <DropdownMenuContent
            align="end"
            class="min-w-44"
          >
            <DropdownMenuRadioGroup v-model="theme">
              <DropdownMenuRadioItem
                v-for="choice in THEMES"
                :key="choice.value"
                :value="choice.value"
              >
                <component
                  :is="choice.icon"
                  class="mr-1"
                  aria-hidden="true"
                />
                {{ choice.label }}
              </DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
          </DropdownMenuContent>
        </DropdownMenu>

        <Tooltip v-if="fullscreen.isSupported.value">
          <TooltipTrigger as-child>
            <button
              type="button"
              data-testid="fullscreen"
              aria-label="Pełny ekran"
              :aria-pressed="fullscreen.isFullscreen.value"
              :class="['hidden md:flex', ICON_BUTTON]"
              @click="fullscreen.toggle()"
            >
              <component
                :is="fullscreen.isFullscreen.value ? Minimize : Maximize"
                class="size-5.5"
                aria-hidden="true"
              />
            </button>
          </TooltipTrigger>
          <TooltipContent>Pełny ekran</TooltipContent>
        </Tooltip>

        <Tooltip>
          <TooltipTrigger as-child>
            <a
              :href="storeUrl"
              target="_blank"
              rel="noopener"
              data-testid="store-link"
              aria-label="Sklep (otwiera się w nowej karcie)"
              :class="['hidden sm:flex', ICON_BUTTON]"
            >
              <Store
                class="size-5.5"
                aria-hidden="true"
              />
            </a>
          </TooltipTrigger>
          <TooltipContent>Sklep (otwiera się w nowej karcie)</TooltipContent>
        </Tooltip>
      </TooltipProvider>

      <span
        class="hidden h-4.5 w-px bg-topbar-item/35 sm:block"
        aria-hidden="true"
      />

      <!-- Not modal: a modal menu hides the rest of the page with aria-hidden while its links and fields still take the focus
           (axe aria-hidden-focus); the menu keeps the focus anyway and closes on Escape and on a click outside. -->
      <DropdownMenu :modal="false">
        <!-- The name comes from the content, so it holds every word the button shows: below 1024 px the login and the roles
             are only visually hidden (sr-only), not removed. -->
        <DropdownMenuTrigger
          data-testid="account"
          class="group flex items-center gap-3 rounded-md px-3 text-left text-topbar-item"
        >
          <StaffAvatar
            :avatar="auth.staff?.avatar ?? null"
          />
          <span class="sr-only lg:not-sr-only lg:flex lg:items-center lg:gap-1.5">
            <span class="flex flex-col items-start">
              <template v-if="auth.staff">
                <span class="sr-only">Konto: </span>
                <span
                  data-testid="username"
                  class="block text-xs font-medium"
                >{{ auth.staff.name ?? auth.staff.username }}</span>
                <span
                  v-if="roles?.first"
                  data-testid="roles"
                  class="mb-0.5 block max-w-44 truncate text-xs leading-none"
                  :title="roles.all.join(', ')"
                >
                  <span class="sr-only">{{ roles.all.length > 1 ? "Role: " : "Rola: " }}{{ roles.all.join(", ") }}</span>
                  <span aria-hidden="true">{{ roles.first }}<template v-if="roles.more > 0"> +{{ roles.more }}</template></span>
                </span>
              </template>
              <span
                v-else
                class="block text-xs font-medium"
              >Konto</span>
            </span>
            <ChevronDown
              class="size-3.5"
              aria-hidden="true"
            />
          </span>
        </DropdownMenuTrigger>
        <DropdownMenuContent
          align="end"
          class="min-w-48"
        >
          <DropdownMenuLabel>Witaj ponownie!</DropdownMenuLabel>
          <template v-if="roles && roles.all.length > 0">
            <DropdownMenuSeparator />
            <!-- Plain text, not items: the roles are only shown, there is nothing to switch (D6). -->
            <div
              data-testid="account-roles"
              class="max-w-64 px-2 py-1.5 text-sm"
            >
              <p class="text-xs text-muted-foreground">
                {{ roles.all.length > 1 ? "Twoje role" : "Twoja rola" }}
              </p>
              <p
                v-for="name in roles.all"
                :key="name"
                class="truncate"
              >
                {{ name }}
              </p>
            </div>
            <DropdownMenuSeparator />
          </template>
          <DropdownMenuItem
            v-if="access"
            as-child
            class="font-medium"
          >
            <RouterLink
              data-testid="profile-link"
              :to="{ name: 'profile' }"
            >
              <CircleUser aria-hidden="true" />
              Profil
            </RouterLink>
          </DropdownMenuItem>
          <DropdownMenuSeparator />
          <DropdownMenuItem
            class="font-medium"
            @select="auth.logout()"
          >
            <LogOut aria-hidden="true" />
            Wyloguj
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>
  </header>
</template>
