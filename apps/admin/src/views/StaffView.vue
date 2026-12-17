<script setup lang="ts">
import { Activity, Eye, KeyRound, Pencil, Plus, ShieldCheck, UserCheck, UserX } from "lucide-vue-next";
import { useMediaQuery } from "@vueuse/core";
import { computed, nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import { toast } from "vue-sonner";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { SelectItem } from "@/components/ui/select";
import { can } from "@/auth/permissions";
import { ariaSortOf } from "@/composables/listSort";
import { roleSummary } from "@/layout/account";
import { NO_VALUE } from "@/lib/personalData";
import StaffAvatar from "@/profile/StaffAvatar.vue";
import { useRoles } from "@/roles/useRoles";
import { ACCOUNT_OPERATIONS, type AccountOperation, runAccountOperation } from "@/staff/accountOperations";
import { fullNameOf, statusBadge, TEST_BADGE, totpBadges } from "@/staff/labels";
import {
  DEFAULT_STAFF_SORT,
  EMPTY_MESSAGE,
  MAX_SEARCH_LENGTH,
  SEARCH_HINT,
  STAFF_SORT_OPTIONS,
  STATUS_FILTERS,
  type StaffAccount,
  TOTP_FILTERS,
  filterValue,
  useStaffList,
} from "@/staff/useStaffList";
import { useAuthStore } from "@/stores/auth";

const list = useStaffList();
const { search, query, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

// Only hides the actions: the API checks the permission and the dominance (`canManageAccount` of each account).
const auth = useAuthStore();
const canAdd = computed(() => can(auth.staff, "staff.accounts.manage"));
const { roles } = useRoles();

// One layout at a time: a table from 640 px, cards below it (the rows and their test ids are never in the DOM twice).
const tableLayout = useMediaQuery("(min-width: 640px)");

const labelOf = (options: readonly { value: string; label: string }[], value: string | null) => options.find((option) => option.value === (value ?? "all"))?.label ?? "";
const roleLabel = computed(() => (query.value.roleId === null ? "Wszystkie" : (roles.value.find((role) => role.id === query.value.roleId)?.name ?? "Wybrana rola")));

function selectRole(value: unknown): void {
  list.selectRole(typeof value === "string" && value !== "all" ? value : null);
}

// The header of „Pracownik” sorts by the last name: the first press gives A–Ż, the next one Ż–A.
function sortBy(column: string): void {
  if (column === "account") {
    list.setSort(query.value.sort === "lastName" ? "-lastName" : "lastName");
  }
}

const columns = computed<ListColumn<StaffAccount>[]>(() => [
  { key: "account", header: "Pracownik", main: true, sortable: true, sort: ariaSortOf(query.value.sort, "lastName") },
  { key: "email", header: "E-mail", hideBelow: "lg", text: (account) => account.email ?? NO_VALUE },
  { key: "roles", header: "Role", text: (account) => roleSummary(account).all.join(", ") || NO_VALUE },
  { key: "totp", header: "TOTP", hideBelow: "md" },
  { key: "status", header: "Status" },
  { key: "actions", header: "Akcje", align: "right" },
]);

const nameOf = (account: StaffAccount) => fullNameOf(account) ?? account.username;

function actionsOf(account: StaffAccount): RowAction[] {
  const actions: RowAction[] = [{ key: "view", label: "Podgląd", icon: Eye, to: { name: "staff-member", params: { staffId: account.id } } }];
  if (canAdd.value && account.canManageAccount) {
    actions.push(
      { key: "edit", label: "Edytuj", icon: Pencil, to: { name: "staff-member", params: { staffId: account.id }, query: { edit: "account" } } },
      account.enabled ? { key: "deactivate", label: "Dezaktywuj", icon: UserX } : { key: "activate", label: "Aktywuj", icon: UserCheck },
    );
  }
  return actions;
}

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const pending = ref<{ operation: AccountOperation; account: StaffAccount } | null>(null);
const dialogOpen = ref(false);
const dialogError = ref<string | null>(null);
const busy = ref(false);

const dialog = computed(() => {
  const operation = ACCOUNT_OPERATIONS[pending.value?.operation ?? "deactivate"];
  return { title: operation.title(pending.value?.account.username ?? ""), description: operation.description, confirm: operation.confirm, destructive: operation.destructive };
});

function onAction(account: StaffAccount, key: string): void {
  if (key === "deactivate" || key === "activate") {
    pending.value = { operation: key, account };
    dialogError.value = null;
    dialogOpen.value = true;
  }
}

async function confirm(): Promise<void> {
  const current = pending.value;
  if (current === null || busy.value) {
    return;
  }
  busy.value = true;
  dialogError.value = null;
  const outcome = await runAccountOperation(current.operation, current.account.id);
  busy.value = false;
  // The list shows the state of the API again: after a success and after a failure that may have done it in part.
  void list.refresh();
  if (!outcome.ok) {
    dialogError.value = outcome.message;
    return;
  }
  dialogOpen.value = false;
  toast.success(ACCOUNT_OPERATIONS[current.operation].done);
}

const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);

// „Wyczyść filtry” goes away with the filters, so the focus goes to the search field.
async function clearFilters() {
  list.clearFilters();
  await nextTick();
  toolbar.value?.focusSearch();
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      title="Pracownicy"
      :crumbs="[{ label: 'Pracownicy i uprawnienia' }, { label: 'Pracownicy' }]"
    />

    <Card class="gap-0 py-0">
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        variant="paces"
        search-label="Szukaj pracownika po loginie, nazwisku lub e-mailu"
        search-placeholder="Login, nazwisko lub e-mail"
        :search-max="MAX_SEARCH_LENGTH"
        :search-rule="SEARCH_HINT"
        search-on-enter
        :filtered="filtered"
        :per-page="query.perPage"
        :sort-options="STAFF_SORT_OPTIONS"
        :sort="query.sort === DEFAULT_STAFF_SORT ? null : query.sort"
        sort-placeholder="Sortuj"
        @update:sort="list.setSort"
        @update:per-page="list.setPerPage"
        @submit="list.submitSearch"
        @clear="clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Rola"
            :icon="ShieldCheck"
            empty-value="all"
            :model-value="query.roleId ?? 'all'"
            :value-text="roleLabel"
            testid="role-filter"
            class="md:w-44"
            @update:model-value="selectRole"
          >
            <SelectItem value="all">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="role in roles"
              :key="role.id"
              :value="role.id"
            >
              {{ role.name }}
            </SelectItem>
          </ListSelect>
          <ListSelect
            label="Status"
            :icon="Activity"
            empty-value="all"
            :model-value="query.status ?? 'all'"
            :value-text="labelOf(STATUS_FILTERS, query.status)"
            testid="status-filter"
            class="md:w-36"
            @update:model-value="list.selectStatus(filterValue(STATUS_FILTERS, $event))"
          >
            <SelectItem
              v-for="option in STATUS_FILTERS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <ListSelect
            label="TOTP"
            :icon="KeyRound"
            empty-value="all"
            :model-value="query.totp ?? 'all'"
            :value-text="labelOf(TOTP_FILTERS, query.totp)"
            testid="totp-filter"
            class="md:w-44"
            @update:model-value="list.selectTotp(filterValue(TOTP_FILTERS, $event))"
          >
            <SelectItem
              v-for="option in TOTP_FILTERS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
        </template>
        <template
          v-if="canAdd"
          #actions
        >
          <Button as-child>
            <RouterLink
              data-testid="add-staff"
              :to="{ name: 'staff-new' }"
            >
              <Plus aria-hidden="true" />
              Dodaj pracownika
            </RouterLink>
          </Button>
        </template>
      </ListToolbar>

      <DataTable
        label="Pracownicy"
        :cards="!tableLayout"
        :columns="columns"
        :rows="items"
        :row-key="(account: StaffAccount) => account.id"
        row-testid="staff-row"
        error-testid="staff-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
        @sort="sortBy"
      >
        <template #cell-account="{ row }">
          <div class="flex items-center gap-3">
            <StaffAvatar :avatar="row.avatar ?? null" />
            <div class="min-w-0">
              <RouterLink
                data-testid="full-name"
                class="block rounded-sm font-bold text-heading hover:underline"
                :to="{ name: 'staff-member', params: { staffId: row.id } }"
              >
                {{ nameOf(row) }}
              </RouterLink>
              <span
                data-testid="username"
                class="block text-xs text-muted-foreground"
              >{{ row.username }}</span>
              <span
                v-if="row.testAccount"
                class="mt-1 flex flex-wrap gap-1"
              >
                <Badge
                  data-testid="badge-test"
                  variant="info"
                >Konto testowe</Badge>
              </span>
            </div>
          </div>
        </template>
        <template #cell-email="{ row }">
          <span
            data-testid="email"
            :title="row.email ?? undefined"
            class="block max-w-64 truncate"
          >{{ row.email ?? NO_VALUE }}</span>
        </template>
        <template #cell-roles="{ row }">
          <span
            data-testid="roles"
            class="flex flex-wrap gap-1"
          >
            <template v-if="roleSummary(row).first !== null">
              <Badge variant="outline">{{ roleSummary(row).first }}</Badge>
              <Badge
                v-if="roleSummary(row).more > 0"
                variant="neutral"
                :title="roleSummary(row).all.slice(1).join(', ')"
                :aria-label="`i jeszcze: ${roleSummary(row).all.slice(1).join(', ')}`"
              >+{{ roleSummary(row).more }}</Badge>
            </template>
            <template v-else>{{ NO_VALUE }}</template>
          </span>
        </template>
        <template #cell-totp="{ row }">
          <span class="flex flex-wrap gap-1">
            <Badge
              v-for="badge in totpBadges(row)"
              :key="badge.key"
              :data-testid="`badge-${badge.key}`"
              :variant="badge.variant"
            >{{ badge.label }}</Badge>
          </span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="status"
            :variant="statusBadge(row).variant"
          >
            {{ statusBadge(row).label }}
          </Badge>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="nameOf(row)"
            :actions="actionsOf(row)"
            @select="(key) => onAction(row, key)"
          />
        </template>

        <template #card="{ row }">
          <div class="flex flex-col gap-2">
            <div class="flex min-w-0 items-center gap-3">
              <StaffAvatar :avatar="row.avatar ?? null" />
              <div class="min-w-0">
                <RouterLink
                  data-testid="full-name"
                  class="block rounded-sm font-bold break-words text-heading hover:underline"
                  :to="{ name: 'staff-member', params: { staffId: row.id } }"
                >
                  {{ nameOf(row) }}
                </RouterLink>
                <span
                  data-testid="username"
                  class="block text-xs break-all text-muted-foreground"
                >{{ row.username }}</span>
                <span
                  data-testid="email"
                  class="block text-xs break-all text-muted-foreground"
                >{{ row.email ?? NO_VALUE }}</span>
              </div>
            </div>
            <span
              data-testid="roles"
              class="text-xs"
            >{{ roleSummary(row).all.join(", ") || NO_VALUE }}</span>
            <span class="flex flex-wrap gap-1">
              <Badge
                data-testid="status"
                :variant="statusBadge(row).variant"
              >{{ statusBadge(row).label }}</Badge>
              <Badge
                v-for="badge in [...totpBadges(row), ...(row.testAccount ? [TEST_BADGE] : [])]"
                :key="badge.key"
                :data-testid="`badge-${badge.key}`"
                :variant="badge.variant"
              >{{ badge.label }}</Badge>
            </span>
            <RowActions
              :name="nameOf(row)"
              :actions="actionsOf(row)"
              @select="(key) => onAction(row, key)"
            />
          </div>
        </template>

        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            :empty-text="EMPTY_MESSAGE"
            @clear="clearFilters"
          />
        </template>
      </DataTable>

      <div
        v-if="loaded && (items.length > 0 || hasPrevious)"
        class="border-t border-separator px-4 py-3"
      >
        <ListPager
          :has-previous="hasPrevious"
          :has-next="hasNext"
          :page-number="pageNumber"
          :range="range"
          :total="total"
          @previous="list.goPrevious"
          @next="list.goNext"
        />
      </div>
    </Card>

    <ConfirmDialog
      v-model:open="dialogOpen"
      :title="dialog.title"
      :description="dialog.description"
      :confirm-label="dialog.confirm"
      :destructive="dialog.destructive"
      :close-on-confirm="false"
      :busy="busy"
      :error="dialogError"
      :fallback-focus="header?.heading ?? null"
      @confirm="confirm"
    />
  </div>
</template>
