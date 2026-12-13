<script setup lang="ts">
import { Download } from "lucide-vue-next";
import { ref } from "vue";
import { RouterLink } from "vue-router";
import { Button } from "@/components/ui/button";
import { createExport, type ExportFilters, type ExportType } from "@/csv/csvExport";
import ListMenuButton from "./ListMenuButton.vue";

/**
 * „Eksportuj CSV” of a list (docs/features/csv-transfer/spec.md, P1): starts an export job of the grid with the search,
 * the filters and the order the list has now (`filters`, read at the click). The file is written in the background and
 * downloaded from „Eksporty”. While the request runs the button stays focusable and off (`aria-disabled`); the outcome,
 * with the link to „Eksporty” after a success, is in a status region that is always on the page.
 *
 * `menu` shows it as the dropdown of the pattern („Eksportuj ▾” with „Eksportuj jako CSV”), for a list whose toolbar
 * follows the Paces screen with that menu (the reviews).
 */
const props = withDefaults(
  defineProps<{
    type: ExportType;
    /** The filters of the list as the API takes them, without the paging. */
    filters: () => ExportFilters;
    /** The text of the button, when a list exports more than one kind of file. */
    label?: string;
    menu?: boolean;
  }>(),
  { label: "Eksportuj CSV", menu: false },
);

const busy = ref(false);
const status = ref("");
const failed = ref(false);
const queued = ref(false);

async function start(): Promise<void> {
  if (busy.value) {
    return;
  }
  busy.value = true;
  failed.value = false;
  queued.value = false;
  status.value = "Dodaję eksport do kolejki…";
  const result = await createExport(props.type, props.filters());
  busy.value = false;
  if ("job" in result) {
    queued.value = true;
    status.value = "Eksport dodany do kolejki.";
  } else {
    failed.value = true;
    status.value = result.error;
  }
}
</script>

<template>
  <div
    class="flex flex-col items-end gap-1"
    :data-export="type"
  >
    <ListMenuButton
      v-if="menu"
      text="Eksportuj"
      :icon="Download"
      :options="[{ value: 'csv', label: 'Eksportuj jako CSV', testid: 'csv-export' }]"
      testid="csv-export-menu"
      :busy="busy"
      @select="start"
    />
    <Button
      v-else
      type="button"
      variant="outline"
      data-testid="csv-export"
      :aria-disabled="busy ? 'true' : undefined"
      @click="start"
    >
      <Download aria-hidden="true" />
      {{ label }}
    </Button>
    <p
      role="status"
      data-testid="csv-export-status"
      class="max-w-72 text-right text-xs empty:hidden"
      :class="failed ? 'text-status-danger' : 'text-muted-foreground'"
    >
      <template v-if="status">
        {{ status }}
        <RouterLink
          v-if="queued"
          data-testid="csv-export-link"
          class="rounded-sm text-interface underline underline-offset-4"
          :to="{ name: 'exports' }"
        >
          Przejdź do eksportów
        </RouterLink>
      </template>
    </p>
  </div>
</template>
