<script setup lang="ts">
import { ImageIcon, Pencil, Plus, Trash2 } from "lucide-vue-next";
import { computed, ref } from "vue";
import { RouterLink } from "vue-router";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { getApiClient } from "@/api/client";
import type { BannerView } from "@/content/useBannerForm";
import { useContentDelete } from "@/content/useContentDelete";
import { useContentList } from "@/content/useContentList";
import { formatMinute } from "@/prices/format";
import { thumbnailSources } from "@/products/thumbnail";

/** The most banners the API holds (docs/features/content/spec.md); the 11th is refused. */
const LIMIT = 10;

const list = useContentList(() => getApiClient().GET("/api/v1/admin/content/banners"), "banerów");
const { items, loading, loaded, error, forbidden } = list;
const atLimit = computed(() => loaded.value && items.value.length >= LIMIT);

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const headingElement = computed(() => header.value?.heading ?? null);

const deletion = useContentDelete<BannerView>({
  remove: (banner) =>
    getApiClient().DELETE("/api/v1/admin/content/banners/{id}", { params: { path: { id: banner.id }, query: { version: banner.version } } }),
  reload: list.retry,
  current: (id) => items.value.find((banner) => banner.id === id),
  success: "Baner usunięty.",
  gone: "Baner został już usunięty.",
});

const windowOf = (banner: BannerView): string => {
  if (banner.visibleFrom === null && banner.visibleUntil === null) {
    return "bez ograniczeń";
  }
  const from = banner.visibleFrom === null ? "początek" : formatMinute(banner.visibleFrom);
  const until = banner.visibleUntil === null ? "bez końca" : formatMinute(banner.visibleUntil);
  return `od ${from} do ${until}`;
};

/** What the store does with a banner now, as the API computed it on read (the panel computes nothing). */
const DISPLAY: Record<BannerView["display"], { label: string; variant: "success" | "info" | "neutral" }> = {
  visible: { label: "Widoczny", variant: "success" },
  scheduled: { label: "Zaplanowany", variant: "info" },
  ended: { label: "Po terminie", variant: "neutral" },
  inactive: { label: "Nieaktywny", variant: "neutral" },
};

const columns: ListColumn<BannerView>[] = [
  { key: "title", header: "Baner", main: true },
  { key: "position", header: "Kolejność", hideBelow: "lg", align: "right", text: (banner) => String(banner.position) },
  { key: "window", header: "Okno wyświetlania", hideBelow: "lg", text: windowOf },
  { key: "status", header: "Stan" },
  { key: "actions", header: "Akcje", align: "right" },
];

const actionsOf = (banner: BannerView): RowAction[] => [
  { key: "edit", label: "Edytuj", icon: Pencil, to: { name: "content-banner", params: { id: banner.id } } },
  { key: "delete", label: "Usuń", icon: Trash2, testid: "banner-delete" },
];

function onAction(banner: BannerView, key: string): void {
  if (key === "delete") {
    deletion.ask(banner);
  }
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      title="Banery"
      :crumbs="[{ label: 'Treści' }, { label: 'Banery' }]"
    />

    <Card class="gap-0 py-0">
      <div
        v-if="!forbidden"
        class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-separator px-4 py-3"
      >
        <p
          v-if="loaded"
          data-testid="banner-count"
          class="text-sm font-semibold text-heading"
        >
          Banery: {{ items.length }} z {{ LIMIT }}
          <span
            v-if="atLimit"
            class="font-normal text-muted-foreground"
          >(limit osiągnięty: usuń albo zmień istniejący baner)</span>
        </p>
        <span v-else />
        <Button
          v-if="!atLimit"
          as-child
        >
          <RouterLink
            data-testid="add-banner"
            :to="{ name: 'content-banner-new' }"
          >
            <Plus aria-hidden="true" />
            Dodaj baner
          </RouterLink>
        </Button>
      </div>

      <DataTable
        label="Lista banerów"
        :columns="columns"
        :rows="items"
        :row-key="(banner: BannerView) => banner.id"
        row-testid="banner-row"
        error-testid="banner-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #lead="{ row }">
          <img
            v-if="thumbnailSources(row.image.variants)"
            data-testid="banner-image"
            class="h-10.5 w-8.5 shrink-0 rounded-md object-cover"
            :src="thumbnailSources(row.image.variants)!.src"
            :srcset="thumbnailSources(row.image.variants)!.srcset"
            sizes="34px"
            width="34"
            height="42"
            :alt="row.imageAlt"
          >
          <span
            v-else
            class="flex h-10.5 w-8.5 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
          >
            <ImageIcon
              class="size-4"
              aria-hidden="true"
            />
          </span>
        </template>
        <template #cell-title="{ row }">
          <RouterLink
            data-testid="banner-link"
            class="rounded-sm font-bold break-words hover:underline"
            :class="row.active ? 'text-heading' : 'text-muted-foreground'"
            :to="{ name: 'content-banner', params: { id: row.id } }"
          >
            {{ row.title }}
          </RouterLink>
        </template>
        <template #cell-position="{ row }">
          <span class="tabular-nums">{{ row.position }}</span>
        </template>
        <template #cell-window="{ row }">
          <span
            data-testid="banner-window"
            class="text-sm tabular-nums"
          >{{ windowOf(row) }}</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="banner-status"
            :variant="DISPLAY[row.display].variant"
          >
            {{ DISPLAY[row.display].label }}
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
            empty-text="Brak banerów. Dodaj pierwszy, żeby strona główna pokazała tablicę z banerami."
          >
            <template #action>
              <Button as-child>
                <RouterLink
                  data-testid="empty-add-banner"
                  :to="{ name: 'content-banner-new' }"
                >
                  <Plus aria-hidden="true" />
                  Dodaj baner
                </RouterLink>
              </Button>
            </template>
          </ListEmpty>
        </template>
      </DataTable>
    </Card>

    <ConfirmDialog
      v-model:open="deletion.open.value"
      :title="`Usunąć baner „${deletion.subject.value?.title ?? ''}”?`"
      description="Baner zniknie ze strony głównej sklepu, a jego miejsce się zwolni. Tego nie da się cofnąć."
      confirm-label="Usuń baner"
      destructive
      :close-on-confirm="false"
      :busy="deletion.busy.value"
      :error="deletion.error.value"
      :fallback-focus="headingElement"
      @confirm="deletion.confirm"
    />
  </div>
</template>
