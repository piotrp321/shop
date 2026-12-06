<script setup lang="ts">
import { Download } from "lucide-vue-next";
import { computed, ref } from "vue";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import { Button } from "@/components/ui/button";
import type { ListTotal } from "@/composables/useCursorPager";
import { type CsvExportResult, saveFile } from "@/csv/csvExport";

/**
 * „Eksportuj CSV” of a list (docs/features/product-csv/spec.md, „Eksport”): downloads the list with its filters and order
 * as the API writes it and saves it under `fileName`. The API puts at most as many rows in the file as the counter
 * of the list counts; when the counter says „ponad …” (`total.capped`), a dialog says before the download that the file
 * holds only the first ones. While the file is read the button stays focusable and off (`aria-disabled`); the progress
 * and a failure are in a status region that is always on the page.
 */
const props = withDefaults(defineProps<{
  /** Reads the file with the filters and the order the list has now. */
  download: () => Promise<CsvExportResult>;
  fileName: string;
  /** The counter of the list; null when it is not known. */
  total: ListTotal | null;
  /** What the list holds, in the genitive plural after a number („10 000 produktów”). */
  items?: string;
}>(), { items: "produktów" });

const busy = ref(false);
const status = ref("");
const failed = ref(false);
const confirming = ref(false);
const number = new Intl.NumberFormat("pl-PL", { useGrouping: "always" });
const limit = computed(() => number.format(props.total?.value ?? 0));

function start(): void {
  if (busy.value) {
    return;
  }
  if (props.total?.capped) {
    confirming.value = true;
    return;
  }
  void run();
}

async function run(): Promise<void> {
  busy.value = true;
  failed.value = false;
  status.value = "Przygotowuję plik CSV…";
  const result = await props.download();
  busy.value = false;
  if ("file" in result) {
    saveFile(result.file, props.fileName);
    status.value = "Plik CSV jest gotowy.";
  } else {
    failed.value = true;
    status.value = result.error;
  }
}
</script>

<template>
  <div class="flex flex-col items-end gap-1">
    <Button
      type="button"
      variant="outline"
      data-testid="csv-export"
      :aria-disabled="busy ? 'true' : undefined"
      @click="start"
    >
      <Download aria-hidden="true" />
      Eksportuj CSV
    </Button>
    <p
      role="status"
      data-testid="csv-export-status"
      class="max-w-72 text-right text-xs empty:hidden"
      :class="failed ? 'text-status-danger' : 'text-muted-foreground'"
    >
      {{ status }}
    </p>
    <ConfirmDialog
      v-model:open="confirming"
      :title="`Eksportować pierwsze ${limit} ${items}?`"
      :description="`Lista ma ponad ${limit} ${items}, a plik ma najwyżej ${limit} pierwszych w kolejności listy. Zawęź filtry, żeby pobrać pozostałe.`"
      :confirm-label="`Eksportuj ${limit}`"
      @confirm="run"
    />
  </div>
</template>
