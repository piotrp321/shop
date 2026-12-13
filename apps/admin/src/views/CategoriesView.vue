<script setup lang="ts">
import { ChevronsDownUp, ChevronsUpDown, Plus, Search } from "lucide-vue-next";
import { computed, nextTick, ref, watch } from "vue";
import { toast } from "vue-sonner";
import { canManageCategories } from "@/auth/permissions";
import type { CategoryActionKey } from "@/categories/actions";
import CategoryFormDialog from "@/categories/CategoryFormDialog.vue";
import CategoryMoveDialog from "@/categories/CategoryMoveDialog.vue";
import CategoryTree from "@/categories/CategoryTree.vue";
import { type CategoryRow, filterRows, findRow, type MoveCommand, moveCommand, placeOf } from "@/categories/tree";
import { type CategoryInput, type CategoryOutcome, useCategoryScreen } from "@/categories/useCategoryScreen";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { restoreListScroll } from "@/composables/listMemory";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { readUrl } from "@/config";
import { foldText } from "@/lib/fold";
import { focusAfterAction } from "@/lib/focus";
import { useAuthStore } from "@/stores/auth";

const screen = useCategoryScreen();
const { rows, loading, loaded, error, busy } = screen;
const storeUrl = readUrl("VITE_STORE_URL");

// Only hides the actions: the API checks the permission. The roles come from /api/v1/admin/me.
const auth = useAuthStore();
const canManage = computed(() => canManageCategories(auth.staff));

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const headingElement = computed<HTMLElement | null>(() => header.value?.heading ?? null);
const treeRegion = ref<HTMLElement | null>(null);

// The search of the tree lives in the address (`q`); it filters the loaded tree by the name and the slug.
const SEARCH_MAX = 100;
const url = useListUrlState({ q: { parse: (raw) => raw.slice(0, SEARCH_MAX), fallback: null } satisfies ListParam<string, null> });
const search = computed(() => url.query.value.q ?? "");
const searching = computed(() => foldText(search.value) !== "");
const filtered = computed(() => (searching.value ? filterRows(rows.value, search.value, foldText) : null));
const shownRows = computed(() => filtered.value?.rows ?? rows.value);
const matches = computed(() => filtered.value?.matches ?? new Set<string>());
const setSearch = (value: string) => url.set({ q: value === "" ? null : value });

const countAll = (level: CategoryRow[]): number => level.reduce((sum, row) => sum + 1 + countAll(row.children), 0);
const total = computed(() => countAll(rows.value));

// The open nodes: the roots when the tree first appears (the second level shows); after that the staff member decides.
// A search opens the ancestors of what it found, in a state of its own, so clearing it brings back the tree as it was.
const expanded = ref<string[]>([]);
const searchExpanded = ref<string[]>([]);
const parentIds = (level: CategoryRow[]): string[] => level.flatMap((row) => (row.children.length > 0 ? [row.id, ...parentIds(row.children)] : []));
let opened = false;
watch(loaded, (isLoaded) => {
  if (isLoaded && !opened) {
    opened = true;
    expanded.value = rows.value.filter((row) => row.children.length > 0).map((row) => row.id);
    // A return to the tree scrolls back to where it was left, as a list does (`listMemory`).
    restoreListScroll();
  }
}, { immediate: true });
watch(filtered, (current) => {
  searchExpanded.value = current?.open ?? [];
}, { immediate: true });
const treeExpanded = computed({
  get: () => (searching.value ? searchExpanded.value : expanded.value),
  set: (value: string[]) => {
    if (searching.value) {
      searchExpanded.value = value;
    } else {
      expanded.value = value;
    }
  },
});
// Opens the parent of a changed category in the tree on screen (the search tree while searching).
const reveal = (id: string | null) => {
  if (id !== null && !treeExpanded.value.includes(id)) {
    treeExpanded.value = [...treeExpanded.value, id];
  }
};
const expandAll = () => (treeExpanded.value = parentIds(shownRows.value));
const collapseAll = () => (treeExpanded.value = []);

// Dragging needs the whole tree in view: the hidden siblings of a search would make the place of a drop a guess.
const dragEnabled = computed(() => canManage.value && !searching.value && !busy.value);

// What the open window is about; kept after it closes so that the text does not change while it fades out.
type Panel =
  | { kind: "add"; parent: CategoryRow | null }
  | { kind: "edit"; row: CategoryRow }
  | { kind: "move"; row: CategoryRow; place: string }
  | { kind: "delete"; row: CategoryRow }
  | { kind: "reparent"; row: CategoryRow; command: MoveCommand; place: string };
const panel = ref<Panel | null>(null);
const formOpen = ref(false);
const moveOpen = ref(false);
const deleteOpen = ref(false);
const deleteError = ref<string | null>(null);
const reparentOpen = ref(false);
const reparentError = ref<string | null>(null);
const opener = ref<HTMLElement | null>(null);
const changeError = ref<string | null>(null);

const formPanel = computed(() => (panel.value?.kind === "add" || panel.value?.kind === "edit" ? panel.value : null));
const movePanel = computed(() => (panel.value?.kind === "move" ? panel.value : null));
const deletePanel = computed(() => (panel.value?.kind === "delete" ? panel.value : null));
const reparentPanel = computed(() => (panel.value?.kind === "reparent" ? panel.value : null));

const formTitle = computed(() => {
  const current = formPanel.value;
  if (current === null || current.kind === "edit") {
    return "Edytuj kategorię";
  }
  return current.parent === null ? "Dodaj kategorię" : "Dodaj podkategorię";
});
const formDescription = computed(() => {
  const current = formPanel.value;
  if (current?.kind === "edit") {
    return `${current.row.name}. Nowy slug zmienia adres kategorii i jej podkategorii w sklepie, a stare adresy przekierowują na nowe.`;
  }
  return current?.kind === "add" && current.parent !== null ? `Podkategoria trafi na koniec kategorii ${current.parent.name}.` : "Kategoria trafi na koniec kategorii głównych.";
});
const formInitial = computed<CategoryInput>(() => (formPanel.value?.kind === "edit" ? { name: formPanel.value.row.name, slug: formPanel.value.row.slug } : { name: "", slug: "" }));

function openAdd(parent: CategoryRow | null, trigger: HTMLElement) {
  changeError.value = null;
  opener.value = trigger;
  panel.value = { kind: "add", parent };
  formOpen.value = true;
}

function onAction(key: CategoryActionKey, row: CategoryRow, trigger: HTMLElement) {
  changeError.value = null;
  opener.value = trigger;
  switch (key) {
    case "add":
      openAdd(row, trigger);
      break;
    case "edit":
      panel.value = { kind: "edit", row };
      formOpen.value = true;
      break;
    case "move":
      panel.value = { kind: "move", row, place: placeOf(rows.value, row.id) };
      moveOpen.value = true;
      break;
    case "delete":
      panel.value = { kind: "delete", row };
      deleteError.value = null;
      deleteOpen.value = true;
      break;
    case "up":
    case "down": {
      const command = moveCommand(rows.value, row.id, key);
      if (command !== null) {
        void change(command);
      }
      break;
    }
    case "store":
      break;
  }
}

function submitForm(input: CategoryInput): Promise<CategoryOutcome> {
  const current = formPanel.value!;
  return current.kind === "edit" ? screen.revise(current.row.id, current.row.version, input) : screen.create({ ...input, parentId: current.parent?.id ?? null });
}

function onSaved(outcome: Extract<CategoryOutcome, { status: "saved" }>) {
  toast.success(outcome.message);
  reveal(outcome.created?.parentId ?? outcome.moved?.parentId ?? null);
}

/**
 * After a change without a window the focus goes back where the action came from, found again in the reloaded tree (a moved
 * row is moved in the page, which takes the focus away): „Więcej” of the row when the action came from it, else the row.
 */
async function focusRow(id: string, fromMenu = false) {
  await nextTick();
  const row = treeRegion.value?.querySelector<HTMLElement>(`[data-category-id="${id}"]`);
  (fromMenu ? row?.querySelector<HTMLElement>("[data-testid=action-more]") : row)?.focus();
}

/** A version conflict in a window of a move or a delete: the tree is reloaded, so the window closes and the alert above the tree says to start again. */
function onStale(message: string) {
  changeError.value = message;
}

/** A change without a window (up, down, a drop): the outcome is a toast or, for a refusal, the alert above the tree. */
async function change(command: MoveCommand): Promise<void> {
  changeError.value = null;
  const fromMenu = opener.value?.dataset.testid === "action-more";
  const outcome = await screen.move(command);
  if (outcome.status === "saved") {
    onSaved(outcome);
    await focusRow(command.id, fromMenu);
    return;
  }
  changeError.value = outcome.problem.message;
  await nextTick();
  focusAfterAction(null, headingElement.value);
}

/** A drop: another place among the same siblings is saved at once, another parent asks first (the addresses and the index of the subtree change). */
function onDrop(command: MoveCommand) {
  const found = findRow(rows.value, command.id);
  if (found === null) {
    return;
  }
  if ((found.parent?.id ?? null) === command.parentId) {
    opener.value = null;
    void change(command);
    return;
  }
  const parent = command.parentId === null ? null : findRow(rows.value, command.parentId);
  const place = parent === null ? "kategorii głównych" : `kategorii ${[placeOf(rows.value, parent.row.id), parent.row.name].filter((part) => part !== "Poziom główny").join(" › ")}`;
  changeError.value = null;
  opener.value = treeRegion.value?.querySelector<HTMLElement>(`[data-category-id="${command.id}"]`) ?? null;
  panel.value = { kind: "reparent", row: found.row, command, place };
  reparentError.value = null;
  reparentOpen.value = true;
}

async function confirmReparent() {
  const current = reparentPanel.value;
  if (current === null) {
    return;
  }
  reparentError.value = null;
  const outcome = await screen.move(current.command);
  if (outcome.status === "saved") {
    reparentOpen.value = false;
    onSaved(outcome);
    await focusRow(current.command.id);
  } else if (outcome.problem.kind === "modified") {
    reparentOpen.value = false;
    onStale(outcome.problem.message);
  } else {
    reparentError.value = outcome.problem.message;
  }
}

async function confirmDelete() {
  const current = deletePanel.value;
  if (current === null) {
    return;
  }
  deleteError.value = null;
  const outcome = await screen.remove(current.row.id);
  if (outcome.status === "saved") {
    deleteOpen.value = false;
    toast.success(outcome.message);
  } else if (outcome.problem.kind === "modified") {
    deleteOpen.value = false;
    onStale(outcome.problem.message);
  } else {
    deleteError.value = outcome.problem.message;
  }
}

async function retry(event: MouseEvent) {
  const trigger = event.currentTarget as HTMLElement;
  await screen.load();
  await nextTick();
  focusAfterAction(trigger, headingElement.value);
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      title="Kategorie"
      :crumbs="[{ label: 'Sklep' }, { label: 'Katalog' }, { label: 'Kategorie' }]"
    />

    <Card class="gap-0 py-0">
      <div class="flex flex-col gap-3 border-b border-dashed border-separator px-5 py-4 md:flex-row md:flex-wrap md:items-center">
        <div class="relative w-full md:w-64 md:shrink-0">
          <Search
            class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
            aria-hidden="true"
          />
          <Input
            :model-value="search"
            type="search"
            data-testid="search"
            class="pl-9"
            :maxlength="SEARCH_MAX"
            placeholder="Szukaj kategorii…"
            aria-label="Szukaj kategorii po nazwie albo slugu"
            :disabled="!loaded"
            @update:model-value="setSearch(String($event ?? ''))"
          />
        </div>
        <div class="flex items-center gap-2 md:ml-auto">
          <Button
            type="button"
            variant="outline"
            data-testid="expand-all"
            :disabled="shownRows.length === 0"
            @click="expandAll"
          >
            <ChevronsUpDown aria-hidden="true" />
            <span class="sr-only sm:not-sr-only">Rozwiń wszystko</span>
          </Button>
          <Button
            type="button"
            variant="outline"
            data-testid="collapse-all"
            :disabled="shownRows.length === 0"
            @click="collapseAll"
          >
            <ChevronsDownUp aria-hidden="true" />
            <span class="sr-only sm:not-sr-only">Zwiń wszystko</span>
          </Button>
          <Button
            v-if="canManage && loaded"
            type="button"
            data-testid="add-category"
            class="ml-auto md:ml-0"
            @click="openAdd(null, $event.currentTarget as HTMLElement)"
          >
            <Plus aria-hidden="true" />
            Dodaj kategorię
          </Button>
        </div>
      </div>

      <Alert
        v-if="error"
        data-testid="categories-error"
        variant="destructive"
        class="m-4 flex w-auto flex-wrap items-center gap-3"
      >
        <AlertDescription>{{ error }}</AlertDescription>
        <Button
          type="button"
          variant="outline"
          data-testid="retry"
          @click="retry"
        >
          Spróbuj ponownie
        </Button>
      </Alert>

      <Alert
        v-if="changeError"
        data-testid="change-error"
        variant="destructive"
        class="m-4 w-auto"
      >
        <AlertDescription>{{ changeError }}</AlertDescription>
      </Alert>

      <div
        v-if="!loaded && loading"
        data-testid="categories-loading"
        role="status"
        class="flex flex-col gap-3 p-4"
      >
        <span class="sr-only">Wczytywanie kategorii…</span>
        <Skeleton
          v-for="line in 6"
          :key="line"
          class="h-9 w-full"
          aria-hidden="true"
        />
      </div>

      <div
        v-else-if="shownRows.length > 0"
        ref="treeRegion"
        :aria-busy="loading || busy ? 'true' : undefined"
      >
        <CategoryTree
          v-model:expanded="treeExpanded"
          :rows="shownRows"
          :tree="rows"
          :can-manage="canManage"
          :drag-enabled="dragEnabled"
          :matches="matches"
          :store-url="storeUrl"
          @action="onAction"
          @move="onDrop"
        />
      </div>

      <ListEmpty
        v-else-if="loaded"
        :filtered="searching"
        empty-text="Nie ma jeszcze żadnych kategorii."
        @clear="setSearch('')"
      >
        <template
          v-if="canManage"
          #action
        >
          <Button
            type="button"
            data-testid="empty-add-category"
            @click="openAdd(null, $event.currentTarget as HTMLElement)"
          >
            <Plus aria-hidden="true" />
            Dodaj kategorię
          </Button>
        </template>
      </ListEmpty>

      <div
        v-if="loaded && rows.length > 0"
        class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 border-t border-separator px-5 py-4 text-sm text-muted-foreground"
      >
        <p
          role="status"
          data-testid="tree-summary"
        >
          {{ searching ? `Pasuje: ${matches.size} z ${total} kategorii` : `Kategorie: ${total}` }}
        </p>
        <p v-if="canManage">
          Kolejność drzewa jest kolejnością w sklepie. {{ searching ? "Wyczyść wyszukiwanie, żeby przeciągać kategorie." : "Przeciągnij kategorię za uchwyt albo użyj „Przenieś…”." }}
        </p>
      </div>
    </Card>

    <CategoryFormDialog
      v-model:open="formOpen"
      :title="formTitle"
      :description="formDescription"
      :submit-label="formPanel?.kind === 'edit' ? 'Zapisz' : 'Dodaj'"
      :initial="formInitial"
      :submit="submitForm"
      :return-focus-to="opener"
      :fallback-focus="headingElement"
      @saved="onSaved"
      @stale="onStale"
    />
    <CategoryMoveDialog
      v-model:open="moveOpen"
      :row="movePanel?.row ?? null"
      :place="movePanel?.place ?? ''"
      :rows="rows"
      :submit="screen.move"
      :return-focus-to="opener"
      :fallback-focus="headingElement"
      @saved="onSaved"
      @stale="onStale"
    />
    <ConfirmDialog
      v-model:open="reparentOpen"
      :title="`Przenieść kategorię ${reparentPanel?.row.name ?? ''}?`"
      :description="`Kategoria trafi do ${reparentPanel?.place ?? ''} razem z podkategoriami. Zmienią się ich adresy w sklepie (stare przekierują na nowe), a ich produkty zostaną przeindeksowane w wyszukiwarce.`"
      confirm-label="Przenieś"
      :close-on-confirm="false"
      :busy="busy"
      :error="reparentError"
      :fallback-focus="headingElement"
      data-testid="reparent-dialog"
      @confirm="confirmReparent"
    />
    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="`Usunąć kategorię ${deletePanel?.row.name ?? ''}?`"
      description="Kategoria zniknie z drzewa, a jej stare adresy przestaną przekierowywać. Usunąć można tylko kategorię bez podkategorii i produktów."
      confirm-label="Usuń kategorię"
      destructive
      :close-on-confirm="false"
      :busy="busy"
      :error="deleteError"
      :fallback-focus="headingElement"
      @confirm="confirmDelete"
    />
  </div>
</template>
