<script setup lang="ts">
import { Pencil, Plus } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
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
import { formatDateTime } from "@/prices/format";
import { formatBenefit, formatScope, STATUS_FILTER_OPTIONS, statusLabel, statusVariant, typeLabel } from "@/promotions/format";
import { canManagePromotions } from "@/auth/permissions";
import { EMPTY_MESSAGE, type PromotionListItem, type PromotionStatus, usePromotionList } from "@/promotions/usePromotionList";
import { useAuthStore } from "@/stores/auth";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import { canExport } from "@/csv/csvExport";

const list = usePromotionList();
const { query, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

// Only hides the action: the API checks the permission. The roles come from /api/v1/admin/me.
const auth = useAuthStore();
const canAdd = computed(() => canManagePromotions(auth.staff));

const statusFilterLabel = computed(() => STATUS_FILTER_OPTIONS.find((option) => option.value === (query.value.status ?? "all"))?.label);

function selectStatus(value: unknown): void {
  const option = STATUS_FILTER_OPTIONS.find((candidate) => candidate.value === value);
  list.selectStatus(option === undefined || option.value === "all" ? null : (option.value as PromotionStatus));
}

const columns: ListColumn<PromotionListItem>[] = [
  { key: "name", header: "Nazwa", main: true },
  { key: "type", header: "Rodzaj", hideBelow: "lg", text: (promotion) => typeLabel(promotion.type) },
  { key: "benefit", header: "Obniżka", align: "right" },
  { key: "starts", header: "Początek", hideBelow: "lg", text: (promotion) => formatDateTime(promotion.startsAt) },
  { key: "ends", header: "Koniec", hideBelow: "lg", text: (promotion) => formatDateTime(promotion.endsAt) },
  { key: "status", header: "Status" },
  { key: "scope", header: "Zasięg", hideBelow: "lg", text: (promotion) => formatScope(promotion) },
  { key: "actions", header: "Akcje", align: "right" },
];

// „Edytuj” only for a role that can change promotions: the name still opens the form, read-only.
function actionsOf(promotion: PromotionListItem): RowAction[] {
  return canAdd.value ? [{ key: "edit", label: "Edytuj", icon: Pencil, to: { name: "promotion", params: { id: promotion.id } } }] : [];
}

const statusFilter = ref<InstanceType<typeof ListSelect> | null>(null);

// „Wyczyść filtry” goes away with the filter, so the focus goes to the first control of the toolbar: the filter.
async function clearFilters() {
  list.clearFilters();
  await nextTick();
  (statusFilter.value?.$el as HTMLElement | undefined)?.querySelector("button")?.focus();
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Promocje"
      :crumbs="[{ label: 'Marketing' }, { label: 'Promocje' }]"
    />

    <Card class="gap-0 py-0">
      <ListToolbar
        :filtered="filtered"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
        @clear="clearFilters"
      >
        <template #filters>
          <ListSelect
            ref="statusFilter"
            label="Status"
            :model-value="query.status ?? 'all'"
            :value-text="statusFilterLabel ?? ''"
            testid="status-filter"
            class="md:w-52"
            @update:model-value="selectStatus"
          >
            <SelectItem
              v-for="option in STATUS_FILTER_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
        </template>
        <template #actions>
          <CsvExportButton
            v-if="canExport(auth.staff, 'promotions') && !forbidden"
            type="promotions"
            :filters="list.exportFilters"
          />
          <Button
            v-if="canAdd"
            as-child
          >
            <RouterLink
              data-testid="add-promotion"
              :to="{ name: 'promotion-new' }"
            >
              <Plus aria-hidden="true" />
              Dodaj promocję
            </RouterLink>
          </Button>
        </template>
      </ListToolbar>

      <DataTable
        label="Lista promocji"
        :columns="columns"
        :rows="items"
        :row-key="(promotion: PromotionListItem) => promotion.id"
        row-testid="promotion-row"
        error-testid="promotions-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-name="{ row }">
          <RouterLink
            data-testid="promotion-link"
            class="rounded-sm font-bold wrap-anywhere text-heading hover:underline"
            :to="{ name: 'promotion', params: { id: row.id } }"
          >
            {{ row.name }}
          </RouterLink>
        </template>
        <template #cell-type="{ row }">
          <span data-testid="promotion-type">{{ typeLabel(row.type) }}</span>
        </template>
        <template #cell-benefit="{ row }">
          <span
            data-testid="promotion-benefit"
            class="tabular-nums"
          >{{ formatBenefit(row.benefitKind, row.benefitValue) }}</span>
        </template>
        <template #cell-starts="{ row }">
          <span data-testid="promotion-starts">{{ formatDateTime(row.startsAt) }}</span>
        </template>
        <template #cell-ends="{ row }">
          <span data-testid="promotion-ends">{{ formatDateTime(row.endsAt) }}</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="promotion-status"
            :variant="statusVariant(row.status)"
          >
            {{ statusLabel(row.status) }}
          </Badge>
        </template>
        <template #cell-scope="{ row }">
          <span data-testid="promotion-scope">{{ formatScope(row) }}</span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.name"
            :actions="actionsOf(row)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            :empty-text="EMPTY_MESSAGE"
            @clear="clearFilters"
          >
            <template
              v-if="canAdd"
              #action
            >
              <Button as-child>
                <RouterLink
                  data-testid="empty-add-promotion"
                  :to="{ name: 'promotion-new' }"
                >
                  <Plus aria-hidden="true" />
                  Dodaj promocję
                </RouterLink>
              </Button>
            </template>
          </ListEmpty>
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
