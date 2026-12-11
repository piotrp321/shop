<script setup lang="ts">
import { ChevronDown, LogOut, Menu, Search, Store } from "lucide-vue-next";
import { computed, ref } from "vue";
import { useRouter } from "vue-router";
import { Button } from "@/components/ui/button";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from "@/components/ui/tooltip";
import { Input } from "@/components/ui/input";
import { readUrl } from "@/config";
import { useAuthStore } from "@/stores/auth";
import { initialsOf, roleLabel } from "./account";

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

const roles = computed(() => auth.staff?.roles.map(roleLabel).join(", ") ?? "");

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
  <!-- The topbar of the pattern (docs/features/admin-design/spec.md, „Wzorzec wyglądu”): the background colour, flat. -->
  <header class="sticky top-0 z-30 flex h-16 shrink-0 items-center gap-3 bg-background px-4 lg:px-5">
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
        class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground"
        aria-hidden="true"
      />
      <Input
        v-model="phrase"
        type="search"
        class="rounded-full bg-search pl-10"
        placeholder="Szukaj produktu…"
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

    <div class="ml-auto flex items-center gap-1 sm:gap-2">
      <TooltipProvider>
        <Tooltip>
          <TooltipTrigger as-child>
            <a
              :href="storeUrl"
              target="_blank"
              rel="noopener"
              data-testid="store-link"
              aria-label="Sklep (otwiera się w nowej karcie)"
              class="flex size-10 items-center justify-center rounded-full text-foreground transition-colors hover:text-interface"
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
        class="mx-1 hidden h-8 w-px bg-input-border/40 sm:block"
        aria-hidden="true"
      />

      <!-- Not modal: a modal menu hides the rest of the page with aria-hidden while its links and fields still take the focus
           (axe aria-hidden-focus); the menu keeps the focus anyway and closes on Escape and on a click outside. -->
      <DropdownMenu :modal="false">
        <!-- The name comes from the content, so it holds every word the button shows (WCAG 2.5.3): below 1024 px the login and
             the roles are only visually hidden (sr-only), not removed. -->
        <DropdownMenuTrigger
          data-testid="account"
          class="group flex items-center gap-2.5 rounded-md p-1 text-left"
        >
          <span
            data-testid="initials"
            class="flex size-8 shrink-0 items-center justify-center rounded-full bg-interface-soft text-xs font-bold text-interface-hover"
            aria-hidden="true"
          >
            {{ auth.staff ? initialsOf(auth.staff.username) : "?" }}
          </span>
          <span class="sr-only leading-tight lg:not-sr-only lg:flex lg:flex-col">
            <template v-if="auth.staff">
              <span class="sr-only">Konto: </span>
              <span
                data-testid="username"
                class="block text-xs font-medium text-heading transition-colors group-hover:text-interface"
              >{{ auth.staff.username }}</span>
              <span
                data-testid="roles"
                class="block text-2xs text-muted-foreground"
              >{{ roles }}</span>
            </template>
            <span
              v-else
              class="block text-xs font-medium text-heading"
            >Konto</span>
          </span>
          <ChevronDown
            class="hidden size-4 text-muted-foreground transition-colors group-hover:text-interface lg:block"
            aria-hidden="true"
          />
        </DropdownMenuTrigger>
        <DropdownMenuContent
          align="end"
          class="min-w-48"
        >
          <DropdownMenuLabel class="text-2xs font-medium text-muted-foreground">
            Witaj ponownie!
          </DropdownMenuLabel>
          <DropdownMenuItem @select="auth.logout()">
            <LogOut aria-hidden="true" />
            Wyloguj
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>
  </header>
</template>
