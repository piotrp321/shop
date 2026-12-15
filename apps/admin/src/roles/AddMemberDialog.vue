<script setup lang="ts">
import { Search } from "lucide-vue-next";
import { nextTick, ref, useId, watch } from "vue";
import { getApiClient } from "@/api/client";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { fullNameOf } from "@/staff/labels";
import { MAX_SEARCH_LENGTH, type StaffAccount } from "@/staff/useStaffList";
import { roleSummary } from "@/layout/account";
import { FORBIDDEN_MESSAGE } from "./messages";
import type { WriteOutcome } from "./useRoles";

/** How many accounts a search shows: the dialog is for picking one, not for browsing. */
const RESULTS = 10;

/**
 * „Dodaj pracownika” of the role details (the template's „Add User” modal): a search of the staff accounts (Enter),
 * then „Dodaj” at the account. The API decides whether the staff member may add them (403: the dominance rule); its
 * refusal stays in the dialog, a success closes it.
 */
const props = defineProps<{ roleId: string; roleName: string; add: (staffId: string) => Promise<WriteOutcome> }>();
const open = defineModel<boolean>("open", { default: false });
const emit = defineEmits<{ added: [account: StaffAccount] }>();

const search = ref("");
const results = ref<StaffAccount[] | null>(null);
const searching = ref(false);
const searchError = ref<string | null>(null);
const adding = ref<string | null>(null);
const addError = ref<string | null>(null);
const errorElement = ref<HTMLElement | null>(null);
const statusId = useId();
let latest = 0;

watch(open, (isOpen) => {
  if (isOpen) {
    search.value = "";
    results.value = null;
    searchError.value = null;
    addError.value = null;
  }
});

async function find(): Promise<void> {
  const term = search.value.trim();
  if (term === "" || [...term].length > MAX_SEARCH_LENGTH) return;
  const request = ++latest;
  searching.value = true;
  searchError.value = null;
  try {
    const result = await getApiClient().GET("/api/v1/admin/staff", { params: { query: { q: term, perPage: RESULTS } } });
    if (request !== latest) return;
    if (result.data) {
      results.value = result.data.items;
    } else {
      searchError.value = result.response.status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się wyszukać pracowników (HTTP ${result.response.status}).`;
    }
  } catch {
    if (request === latest) searchError.value = "Nie udało się wyszukać pracowników. Sprawdź połączenie z API.";
  } finally {
    if (request === latest) searching.value = false;
  }
}

const isMember = (account: StaffAccount) => account.roles.some((role) => role.id === props.roleId);

async function addAccount(account: StaffAccount): Promise<void> {
  if (adding.value !== null) return;
  adding.value = account.id;
  addError.value = null;
  const outcome = await props.add(account.id);
  adding.value = null;
  if (outcome.ok) {
    open.value = false;
    emit("added", account);
    return;
  }
  addError.value = outcome.message;
  await nextTick();
  errorElement.value?.focus();
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent
      data-testid="add-member-dialog"
      class="sm:max-w-xl"
    >
      <DialogHeader>
        <DialogTitle>Dodaj pracownika do roli {{ roleName }}</DialogTitle>
        <DialogDescription>Wyszukaj konto po loginie, imieniu, nazwisku albo e-mailu i naciśnij Enter.</DialogDescription>
      </DialogHeader>

      <form
        class="relative"
        role="search"
        @submit.prevent="find"
      >
        <Search
          class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden="true"
        />
        <Input
          v-model="search"
          data-testid="member-search"
          type="search"
          class="pl-9"
          :maxlength="MAX_SEARCH_LENGTH"
          placeholder="Szukaj pracownika…"
          aria-label="Szukaj pracownika"
          :aria-describedby="statusId"
        />
      </form>

      <p
        :id="statusId"
        role="status"
        class="text-sm text-muted-foreground"
      >
        <template v-if="searching">
          Szukam…
        </template>
        <template v-else-if="results !== null && results.length === 0">
          Nie znaleźliśmy takiego pracownika.
        </template>
        <template v-else-if="results !== null">
          Wyniki: {{ results.length }}{{ results.length === RESULTS ? " (pierwsze, zawęź wyszukiwanie)" : "" }}
        </template>
      </p>

      <Alert
        v-if="searchError"
        variant="destructive"
        data-testid="member-search-error"
      >
        <AlertDescription>{{ searchError }}</AlertDescription>
      </Alert>
      <div
        v-if="addError"
        ref="errorElement"
        role="alert"
        tabindex="-1"
        data-testid="member-add-error"
        class="rounded-md border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive outline-none"
      >
        {{ addError }}
      </div>

      <ul
        v-if="results !== null && results.length > 0"
        class="flex max-h-80 flex-col overflow-y-auto rounded-md border border-separator"
        data-testid="member-results"
      >
        <li
          v-for="account in results"
          :key="account.id"
          class="flex flex-wrap items-center justify-between gap-3 border-b border-separator px-4 py-2.5 last:border-b-0"
        >
          <div class="min-w-0 text-sm">
            <p class="font-semibold break-words text-heading">
              {{ fullNameOf(account) ?? account.username }}
            </p>
            <p class="break-words text-muted-foreground">
              {{ account.username }}<template v-if="account.email">
                · {{ account.email }}
              </template>
            </p>
            <p
              v-if="roleSummary(account).all.length > 0"
              class="text-xs text-muted-foreground"
            >
              {{ roleSummary(account).all.join(", ") }}
            </p>
          </div>
          <span
            v-if="isMember(account)"
            class="text-sm text-muted-foreground"
          >Ma już tę rolę</span>
          <Button
            v-else
            size="sm"
            variant="interface"
            :data-testid="`member-add-${account.username}`"
            :aria-label="`Dodaj do roli: ${fullNameOf(account) ?? account.username}`"
            :aria-disabled="adding !== null ? 'true' : undefined"
            @click="addAccount(account)"
          >
            {{ adding === account.id ? "Dodaję…" : "Dodaj" }}
          </Button>
        </li>
      </ul>
    </DialogContent>
  </Dialog>
</template>
