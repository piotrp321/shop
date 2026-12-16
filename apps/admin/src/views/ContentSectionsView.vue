<script setup lang="ts">
import { Pencil, Plus, Trash2 } from "lucide-vue-next";
import { computed, ref } from "vue";
import { RouterLink } from "vue-router";
import { getApiClient } from "@/api/client";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useCategoryTree } from "@/composables/useCategoryTree";
import { categoryNames } from "@/content/categoryNames";
import FeaturedCategories from "@/content/FeaturedCategories.vue";
import { useContentDelete } from "@/content/useContentDelete";
import { useContentList } from "@/content/useContentList";
import { KIND_LABELS, type SectionView } from "@/content/useSectionForm";

/** The most sections the API holds (docs/features/content/spec.md); the 9th is refused. */
const LIMIT = 8;

const list = useContentList(() => getApiClient().GET("/api/v1/admin/content/home-sections"), "sekcji");
const { items, loading, loaded, error, forbidden } = list;
const { nodes: categories } = useCategoryTree();
const atLimit = computed(() => loaded.value && items.value.length >= LIMIT);

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const headingElement = computed(() => header.value?.heading ?? null);

const deletion = useContentDelete<SectionView>({
  remove: (section) =>
    getApiClient().DELETE("/api/v1/admin/content/home-sections/{id}", { params: { path: { id: section.id }, query: { version: section.version } } }),
  reload: list.retry,
  current: (id) => items.value.find((section) => section.id === id),
  success: "Sekcja usunięta.",
  gone: "Sekcja została już usunięta.",
});

const names = computed(() => categoryNames(categories.value));
const kindOf = (section: SectionView): string =>
  section.kind === "category" ? `${KIND_LABELS.category}: ${(section.categoryId !== null && names.value.get(section.categoryId)) || "kategoria"}` : KIND_LABELS[section.kind];

const columns: ListColumn<SectionView>[] = [
  { key: "title", header: "Sekcja", main: true },
  { key: "kind", header: "Rodzaj", hideBelow: "md", text: kindOf },
  { key: "position", header: "Kolejność", hideBelow: "lg", align: "right", text: (section) => String(section.position) },
  { key: "status", header: "Stan" },
  { key: "actions", header: "Akcje", align: "right" },
];

const actionsOf = (section: SectionView): RowAction[] => [
  { key: "edit", label: "Edytuj", icon: Pencil, to: { name: "content-section", params: { id: section.id } } },
  { key: "delete", label: "Usuń", icon: Trash2, testid: "section-delete" },
];

function onAction(section: SectionView, key: string): void {
  if (key === "delete") {
    deletion.ask(section);
  }
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      title="Sekcje strony głównej"
      :crumbs="[{ label: 'Treści' }, { label: 'Sekcje strony głównej' }]"
    />

    <Card class="gap-0 py-0">
      <div
        v-if="!forbidden"
        class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-separator px-4 py-3"
      >
        <p
          v-if="loaded"
          data-testid="section-count"
          class="text-sm font-semibold text-heading"
        >
          Sekcje: {{ items.length }} z {{ LIMIT }}
          <span
            v-if="atLimit"
            class="font-normal text-muted-foreground"
          >(limit osiągnięty: usuń albo zmień istniejącą sekcję)</span>
        </p>
        <span v-else />
        <Button
          v-if="!atLimit"
          as-child
        >
          <RouterLink
            data-testid="add-section"
            :to="{ name: 'content-section-new' }"
          >
            <Plus aria-hidden="true" />
            Dodaj sekcję
          </RouterLink>
        </Button>
      </div>

      <DataTable
        label="Lista sekcji strony głównej"
        :columns="columns"
        :rows="items"
        :row-key="(section: SectionView) => section.id"
        row-testid="section-row"
        error-testid="section-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-title="{ row }">
          <RouterLink
            data-testid="section-link"
            class="rounded-sm font-bold break-words hover:underline"
            :class="row.active ? 'text-heading' : 'text-muted-foreground'"
            :to="{ name: 'content-section', params: { id: row.id } }"
          >
            {{ row.title }}
          </RouterLink>
        </template>
        <template #cell-kind="{ row }">
          <span data-testid="section-kind">{{ kindOf(row) }}</span>
        </template>
        <template #cell-position="{ row }">
          <span class="tabular-nums">{{ row.position }}</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="section-status"
            :variant="row.active ? 'success' : 'neutral'"
          >
            {{ row.active ? "Aktywna" : "Nieaktywna" }}
          </Badge>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.title"
            :actions="actionsOf(row)"
            @select="(key) => onAction(row, key)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="false"
            empty-text="Brak sekcji. Dodaj pierwszą, żeby strona główna pokazała produkty pod tablicą."
          >
            <template #action>
              <Button as-child>
                <RouterLink
                  data-testid="empty-add-section"
                  :to="{ name: 'content-section-new' }"
                >
                  <Plus aria-hidden="true" />
                  Dodaj sekcję
                </RouterLink>
              </Button>
            </template>
          </ListEmpty>
        </template>
      </DataTable>
    </Card>

    <ConfirmDialog
      v-model:open="deletion.open.value"
      :title="`Usunąć sekcję „${deletion.subject.value?.title ?? ''}”?`"
      description="Sekcja zniknie ze strony głównej sklepu, a jej miejsce się zwolni. Tego nie da się cofnąć."
      confirm-label="Usuń sekcję"
      destructive
      :close-on-confirm="false"
      :busy="deletion.busy.value"
      :error="deletion.error.value"
      :fallback-focus="headingElement"
      @confirm="deletion.confirm"
    />

    <FeaturedCategories :nodes="categories" />
  </div>
</template>
