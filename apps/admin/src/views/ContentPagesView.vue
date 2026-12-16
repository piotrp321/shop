<script setup lang="ts">
import { Pencil } from "lucide-vue-next";
import { RouterLink } from "vue-router";
import { getApiClient } from "@/api/client";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Card } from "@/components/ui/card";
import type { PageView } from "@/content/usePageForm";
import { useContentList } from "@/content/useContentList";
import { formatDateTime } from "@/prices/format";

const list = useContentList(() => getApiClient().GET("/api/v1/admin/content/pages"), "stron");
const { items, loading, loaded, error, forbidden } = list;

const columns: ListColumn<PageView>[] = [
  { key: "title", header: "Strona", main: true },
  { key: "slug", header: "Adres", hideBelow: "lg", text: (page) => `/${page.slug}` },
  { key: "sections", header: "Sekcje", hideBelow: "lg", align: "right", text: (page) => String(page.sections.length) },
  { key: "updatedAt", header: "Zmieniona", hideBelow: "md", text: (page) => formatDateTime(page.updatedAt) },
  { key: "actions", header: "Akcje", align: "right" },
];

const actionsOf = (page: PageView): RowAction[] => [{ key: "edit", label: "Edytuj", icon: Pencil, to: { name: "content-page", params: { slug: page.slug } } }];
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      title="Strony informacyjne"
      :crumbs="[{ label: 'Treści' }, { label: 'Strony informacyjne' }]"
    />

    <Card class="gap-0 py-0">
      <DataTable
        label="Lista stron informacyjnych"
        :columns="columns"
        :rows="items"
        :row-key="(page: PageView) => page.slug"
        row-testid="page-row"
        error-testid="page-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-title="{ row }">
          <RouterLink
            data-testid="page-link"
            class="rounded-sm font-bold break-words text-heading hover:underline"
            :to="{ name: 'content-page', params: { slug: row.slug } }"
          >
            {{ row.title }}
          </RouterLink>
        </template>
        <template #cell-slug="{ row }">
          <span class="text-sm text-muted-foreground">/{{ row.slug }}</span>
        </template>
        <template #cell-sections="{ row }">
          <span class="tabular-nums">{{ row.sections.length }}</span>
        </template>
        <template #cell-updatedAt="{ row }">
          <span class="text-sm tabular-nums">{{ formatDateTime(row.updatedAt) }}</span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.title"
            :actions="actionsOf(row)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="false"
            empty-text="Brak stron informacyjnych. Strony zakłada seed danych demo; ich nie można dodać z panelu."
          />
        </template>
      </DataTable>
    </Card>
  </div>
</template>
