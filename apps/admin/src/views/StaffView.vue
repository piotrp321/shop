<script setup lang="ts">
import { useMediaQuery } from "@vueuse/core";
import { nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { roleSummary } from "@/layout/account";
import { NO_VALUE } from "@/lib/personalData";
import { accountBadges, fullNameOf, totpBadges } from "@/staff/labels";
import { EMPTY_MESSAGE, MAX_SEARCH_LENGTH, SEARCH_HINT, type StaffAccount, useStaffList } from "@/staff/useStaffList";

const list = useStaffList();
const { search, query, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

// One layout at a time: a table from 640 px, cards below it (the rows and their test ids are never in the DOM twice).
const tableLayout = useMediaQuery("(min-width: 640px)");

const rolesOf = (account: StaffAccount) => roleSummary(account).all.join(", ") || NO_VALUE;

const columns: ListColumn<StaffAccount>[] = [
  { key: "account", header: "Pracownik", main: true },
  { key: "roles", header: "Role", text: rolesOf },
  { key: "totp", header: "Logowanie dwuetapowe" },
  { key: "email", header: "E-mail", hideBelow: "lg", text: (account) => account.email ?? NO_VALUE },
];

const toolbar = ref<InstanceType<typeof ListToolbar> | null>(null);

// „Wyczyść filtry” goes away with the search, so the focus goes to the search field.
async function clearFilters() {
  list.clearFilters();
  await nextTick();
  toolbar.value?.focusSearch();
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      title="Pracownicy"
      :crumbs="[{ label: 'Pracownicy i uprawnienia' }, { label: 'Pracownicy' }]"
    />

    <Card class="gap-0 py-0">
      <ListToolbar
        ref="toolbar"
        v-model:search="search"
        search-label="Szukaj pracownika po loginie, nazwisku lub e-mailu"
        search-placeholder="Login, nazwisko lub e-mail"
        :search-max="MAX_SEARCH_LENGTH"
        :search-rule="SEARCH_HINT"
        :filtered="filtered"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
        @submit="list.submitSearch"
        @clear="clearFilters"
      />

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
      >
        <template #cell-account="{ row }">
          <RouterLink
            data-testid="username"
            class="block rounded-sm font-bold text-heading hover:underline"
            :to="{ name: 'staff-member', params: { staffId: row.id } }"
          >
            {{ row.username }}
          </RouterLink>
          <span
            data-testid="full-name"
            class="block text-xs text-muted-foreground"
          >{{ fullNameOf(row) ?? NO_VALUE }}</span>
          <span
            v-if="accountBadges(row).length > 0"
            class="mt-1 flex flex-wrap gap-1"
          >
            <Badge
              v-for="badge in accountBadges(row)"
              :key="badge.key"
              :data-testid="`badge-${badge.key}`"
              :variant="badge.variant"
            >{{ badge.label }}</Badge>
          </span>
        </template>
        <template #cell-roles="{ row }">
          <span data-testid="roles">{{ rolesOf(row) }}</span>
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
        <template #cell-email="{ row }">
          <span
            data-testid="email"
            :title="row.email ?? undefined"
            class="block max-w-64 truncate"
          >{{ row.email ?? NO_VALUE }}</span>
        </template>

        <template #card="{ row }">
          <div class="flex flex-col gap-2">
            <div class="min-w-0">
              <RouterLink
                data-testid="username"
                class="block rounded-sm font-bold break-all text-heading hover:underline"
                :to="{ name: 'staff-member', params: { staffId: row.id } }"
              >
                {{ row.username }}
              </RouterLink>
              <span
                data-testid="full-name"
                class="block text-xs text-muted-foreground"
              >{{ fullNameOf(row) ?? NO_VALUE }}</span>
              <span
                data-testid="email"
                class="block text-xs break-all text-muted-foreground"
              >{{ row.email ?? NO_VALUE }}</span>
            </div>
            <span
              data-testid="roles"
              class="text-xs"
            >{{ rolesOf(row) }}</span>
            <span class="flex flex-wrap gap-1">
              <Badge
                v-for="badge in [...totpBadges(row), ...accountBadges(row)]"
                :key="badge.key"
                :data-testid="`badge-${badge.key}`"
                :variant="badge.variant"
              >{{ badge.label }}</Badge>
            </span>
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
  </div>
</template>
