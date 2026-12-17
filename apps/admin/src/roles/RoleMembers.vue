<script setup lang="ts">
import { useMediaQuery } from "@vueuse/core";
import { Eye, Plus, UserMinus } from "lucide-vue-next";
import { nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import { toast } from "vue-sonner";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { NO_VALUE } from "@/lib/personalData";
import { focusAfterAction } from "@/lib/focus";
import { MAX_SEARCH_LENGTH, SEARCH_HINT } from "@/staff/useStaffList";
import AddMemberDialog from "./AddMemberDialog.vue";
import type { useRole } from "./useRole";
import type { RoleMember, RoleView } from "./types";

/**
 * The members table of the role details (the template's users table next to the role card): the search and page size
 * in the address, „Dodaj pracownika” and „Odbierz rolę” at a row when the staff member may change the role.
 */
const props = defineProps<{
  role: RoleView;
  members: ReturnType<typeof useRole>["members"];
  manage: boolean;
  addMember: (staffId: string) => Promise<{ ok: true } | { ok: false; message: string }>;
  removeMember: (staffId: string) => Promise<{ ok: true } | { ok: false; message: string }>;
  fallbackFocus: HTMLElement | null;
}>();
const emit = defineEmits<{ changed: [] }>();

// The object of refs is the one `useRole` returned for this role: its refs bind like the view's own.
const { search } = props.members;

const tableLayout = useMediaQuery("(min-width: 640px)");
const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);
const addButton = ref<InstanceType<typeof Button> | null>(null);

const nameOf = (member: RoleMember) => [member.firstName, member.lastName].filter(Boolean).join(" ") || member.username;

const columns: ListColumn<RoleMember>[] = [
  { key: "member", header: "Pracownik", main: true },
  { key: "email", header: "E-mail", hideBelow: "lg", text: (member) => member.email ?? NO_VALUE },
  { key: "status", header: "Status" },
  { key: "actions", header: "Akcje", align: "right" },
];

function actionsOf(member: RoleMember): RowAction[] {
  const actions: RowAction[] = [{ key: "open", label: "Otwórz", icon: Eye, to: { name: "staff-member", params: { staffId: member.id } } }];
  if (props.manage) actions.push({ key: "remove", label: "Odbierz rolę", icon: UserMinus });
  return actions;
}

const adding = ref(false);
const removing = ref<RoleMember | null>(null);
const confirmOpen = ref(false);
const busy = ref(false);
const removeError = ref<string | null>(null);
let trigger: HTMLElement | null = null;

function select(key: string, member: RoleMember, from: HTMLElement) {
  if (key !== "remove") return;
  removing.value = member;
  removeError.value = null;
  trigger = from;
  confirmOpen.value = true;
}

async function confirmRemove() {
  const member = removing.value;
  if (member === null || busy.value) return;
  busy.value = true;
  const outcome = await props.removeMember(member.id);
  busy.value = false;
  if (!outcome.ok) {
    removeError.value = outcome.message;
    return;
  }
  confirmOpen.value = false;
  toast.success(`${nameOf(member)} nie ma już roli ${props.role.name}.`);
  emit("changed");
  await nextTick();
  focusAfterAction(trigger, props.fallbackFocus);
}

async function added(account: { username: string; firstName?: string | null; lastName?: string | null }) {
  toast.success(`Dodano ${[account.firstName, account.lastName].filter(Boolean).join(" ") || account.username} do roli ${props.role.name}.`);
  emit("changed");
  await nextTick();
  (addButton.value?.$el as HTMLElement | undefined)?.focus();
}

async function clearFilters() {
  props.members.clearFilters();
  await nextTick();
  toolbar.value?.focusSearch();
}
</script>

<template>
  <div class="flex flex-col">
    <ListToolbar
      ref="toolbar"
      v-model:search="search"
      variant="paces"
      search-label="Szukaj członka roli po loginie, nazwisku lub e-mailu"
      search-placeholder="Szukaj członków…"
      :search-max="MAX_SEARCH_LENGTH"
      :search-rule="SEARCH_HINT"
      search-on-enter
      :filtered="members.filtered.value"
      :per-page="members.query.value.perPage"
      @update:per-page="members.setPerPage"
      @submit="members.submitSearch"
      @clear="clearFilters"
    >
      <template
        v-if="manage"
        #actions
      >
        <Button
          ref="addButton"
          variant="secondary"
          data-testid="member-add"
          @click="adding = true"
        >
          <Plus aria-hidden="true" />
          Dodaj pracownika
        </Button>
      </template>
    </ListToolbar>

    <DataTable
      :label="`Członkowie roli ${role.name}`"
      :cards="!tableLayout"
      :columns="columns"
      :rows="members.items.value"
      :row-key="(member: RoleMember) => member.id"
      row-testid="member-row"
      error-testid="members-error"
      :loading="members.loading.value"
      :loaded="members.loaded.value"
      :error="members.error.value"
      :forbidden="members.forbidden.value"
      :retry="members.retry"
    >
      <template #cell-member="{ row }">
        <RouterLink
          data-testid="member-name"
          class="block rounded-sm font-bold text-heading hover:underline"
          :to="{ name: 'staff-member', params: { staffId: row.id } }"
        >
          {{ nameOf(row) }}
        </RouterLink>
        <span class="block text-xs text-muted-foreground">{{ row.username }}</span>
      </template>
      <template #cell-email="{ row }">
        <span
          :title="row.email ?? undefined"
          class="block max-w-64 truncate"
        >{{ row.email ?? NO_VALUE }}</span>
      </template>
      <template #cell-status="{ row }">
        <Badge :variant="row.enabled ? 'success' : 'danger'">
          {{ row.enabled ? "Aktywne" : "Nieaktywne" }}
        </Badge>
      </template>
      <template #cell-actions="{ row }">
        <RowActions
          :name="nameOf(row)"
          :actions="actionsOf(row)"
          @select="(key, from) => select(key, row, from)"
        />
      </template>

      <template #card="{ row }">
        <div class="flex flex-col gap-2">
          <div class="min-w-0">
            <RouterLink
              data-testid="member-name"
              class="block rounded-sm font-bold break-all text-heading hover:underline"
              :to="{ name: 'staff-member', params: { staffId: row.id } }"
            >
              {{ nameOf(row) }}
            </RouterLink>
            <span class="block text-xs break-all text-muted-foreground">{{ row.username }} · {{ row.email ?? NO_VALUE }}</span>
          </div>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <Badge :variant="row.enabled ? 'success' : 'danger'">
              {{ row.enabled ? "Aktywne" : "Nieaktywne" }}
            </Badge>
            <RowActions
              :name="nameOf(row)"
              :actions="actionsOf(row)"
              @select="(key, from) => select(key, row, from)"
            />
          </div>
        </div>
      </template>

      <template #empty>
        <ListEmpty
          :filtered="members.filtered.value"
          :later-page="members.hasPrevious.value"
          empty-text="Ta rola nie ma jeszcze członków."
          @clear="clearFilters"
        />
      </template>
    </DataTable>

    <div
      v-if="members.loaded.value && (members.items.value.length > 0 || members.hasPrevious.value)"
      class="border-t border-separator px-4 py-3"
    >
      <ListPager
        :has-previous="members.hasPrevious.value"
        :has-next="members.hasNext.value"
        :page-number="members.pageNumber.value"
        :range="members.range.value"
        :total="members.total.value"
        @previous="members.goPrevious"
        @next="members.goNext"
      />
    </div>

    <AddMemberDialog
      v-if="manage"
      v-model:open="adding"
      :role-id="role.id"
      :role-name="role.name"
      :add="addMember"
      @added="added"
    />
    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="`Odebrać rolę ${role.name}?`"
      :description="`${removing === null ? '' : nameOf(removing)} straci uprawnienia tej roli, chyba że ma je z innej roli albo indywidualnie.`"
      confirm-label="Odbierz rolę"
      destructive
      :close-on-confirm="false"
      :busy="busy"
      :error="removeError"
      :fallback-focus="fallbackFocus"
      @confirm="confirmRemove"
    />
  </div>
</template>
