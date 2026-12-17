<script setup lang="ts">
import { Ban, CircleDot, Download, History, Layers, RotateCw, Trash2 } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { toast } from "vue-sonner";
import { can } from "@/auth/permissions";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import DateTimeCell from "@/components/list/DateTimeCell.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { SelectItem } from "@/components/ui/select";
import { EXPORT_STATUSES as STATUSES, type ExportJob, exportTypeLabel, exportTypesFor } from "@/csv/csvExport";
import { type ExportActionResult, type ExportAuthor, type ExportDownload, isActive, useExportList } from "@/csv/useExportList";
import { focusAfterAction } from "@/lib/focus";
import { formatDateTime } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";

const list = useExportList();
const { query, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

// Only the administrator sees the jobs of others; the API shows everyone else their own either way.
const auth = useAuthStore();
const seesAll = computed(() => can(auth.staff, "system.transfers.view_all"));

const AUTHOR_OPTIONS: { value: ExportAuthor; label: string }[] = [
  { value: "all", label: "Wszyscy" },
  { value: "mine", label: "Moje" },
];
const authorLabel = computed(() => AUTHOR_OPTIONS.find((option) => option.value === query.value.author)?.label);

function selectAuthor(value: unknown): void {
  const option = AUTHOR_OPTIONS.find((candidate) => candidate.value === value);
  if (option !== undefined) {
    list.setAuthor(option.value);
  }
}

// The filters „Typ” and „Status”: „Wszystkie” is no parameter in the address and none in the request.
const ALL = "__all__";
const typeOptions = computed(() => exportTypesFor(auth.staff));
const STATUS_OPTIONS = (Object.keys(STATUSES) as ExportJob["status"][]).map((value) => ({ value, label: STATUSES[value].label }));
// A type from the address outside the options of the role still names itself, so the empty list is explained.
const typeFilterLabel = computed(() => (query.value.type === null ? "Wszystkie" : exportTypeLabel(query.value.type)));
const statusFilterLabel = computed(() => (query.value.status === null ? "Wszystkie" : STATUSES[query.value.status].label));

function selectType(value: unknown): void {
  list.setType(typeOptions.value.find((option) => option.value === value)?.value ?? null);
}

function selectStatus(value: unknown): void {
  list.setStatus(STATUS_OPTIONS.find((option) => option.value === value)?.value ?? null);
}

const number = new Intl.NumberFormat("pl-PL", { useGrouping: "always" });
const decimal = new Intl.NumberFormat("pl-PL", { maximumFractionDigits: 1 });
const MEGABYTE = 1024 * 1024;

function sizeOf(bytes: number): string {
  return bytes < MEGABYTE ? `${decimal.format(bytes / 1024)} kB` : `${decimal.format(bytes / MEGABYTE)} MB`;
}

// The API names a day filter with the day as it was sent („Od: 2026-12-11”); the list shows days as dd.mm.rrrr, like its
// dates. Only a whole day filter changes: a searched phrase or a code that looks like a day stays as it was typed.
const polishDays = (label: string) => label.replace(/^(Od|Do|Złożone od|Złożone do): (\d{4})-(\d{2})-(\d{2})$/, "$1: $4.$3.$2");
const filtersOf = (job: ExportJob) => (job.filterLabels.length > 0 ? job.filterLabels.map(polishDays).join(", ") : "Bez filtrów");
const rowsOf = (job: ExportJob) => (job.status === "pending" ? "—" : number.format(job.rows));
const sizeText = (job: ExportJob) => (job.status === "pending" ? "—" : sizeOf(job.size));
const nameOf = (job: ExportJob) => `eksport ${exportTypeLabel(job.type)} z ${formatDateTime(job.createdAt)}`;

const columns: ListColumn<ExportJob>[] = [
  { key: "type", header: "Typ", main: true },
  { key: "author", header: "Autor", hideBelow: "lg", text: (job) => job.staffName },
  { key: "createdAt", header: "Data", hideBelow: "md", text: (job) => formatDateTime(job.createdAt) },
  { key: "filters", header: "Filtry", hideBelow: "lg", text: filtersOf },
  { key: "status", header: "Status" },
  { key: "rows", header: "Wiersze", align: "right", hideBelow: "md", text: rowsOf },
  { key: "size", header: "Rozmiar", align: "right", hideBelow: "md", text: sizeText },
  { key: "actions", header: "Akcje", align: "right" },
];

function actionsOf(job: ExportJob): RowAction[] {
  const actions: RowAction[] = [];
  if (job.status === "completed") {
    actions.push({ key: "download", label: "Pobierz", icon: Download, testid: "export-download" });
    if (seesAll.value) {
      actions.push({ key: "audit", label: "Historia pobrań", icon: History, testid: "export-audit" });
    }
  }
  // Cancelling and deleting a job of another author needs its own permission; the API says who may (canManage).
  if (isActive(job)) {
    if (job.canManage) {
      actions.push({ key: "cancel", label: "Anuluj", icon: Ban, testid: "export-cancel" });
    }
  } else {
    actions.push({ key: "repeat", label: "Ponów", icon: RotateCw, testid: "export-repeat" });
    if (job.canManage) {
      actions.push({ key: "delete", label: "Usuń", icon: Trash2, testid: "export-delete" });
    }
  }
  return actions;
}

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const headingElement = computed(() => header.value?.heading ?? null);

// What an action without a window could not do (or the list read again after it): said above the list, with the focus.
const notice = ref<string | null>(null);
const noticeAlert = ref<InstanceType<typeof Alert> | null>(null);
// One action at a time: a second click while the first runs does nothing.
const acting = ref(false);

async function showNotice(message: string): Promise<void> {
  notice.value = message;
  await nextTick();
  (noticeAlert.value?.$el as HTMLElement | undefined)?.focus();
}

// The file comes as an attachment (Content-Disposition of the object), so following the link downloads it and the page stays.
function startDownload(url: string): void {
  const link = document.createElement("a");
  link.href = url;
  link.hidden = true;
  document.body.append(link);
  link.click();
  link.remove();
}

async function afterAction(result: ExportActionResult, trigger: HTMLElement, success: string | null): Promise<void> {
  if (result.status === "refreshed" || result.status === "failed") {
    await showNotice(result.message);
    return;
  }
  if (result.status === "download") {
    startDownload(result.url);
    return;
  }
  if (success !== null) {
    toast.success(success);
  }
  await nextTick();
  focusAfterAction(trigger, headingElement.value);
}

// ---- The confirmation of „Anuluj” and „Usuń” ------------------------------------------------------------------------

const confirming = ref<{ job: ExportJob; kind: "cancel" | "delete" } | null>(null);
const dialogOpen = ref(false);
const dialogError = ref<string | null>(null);

const dialog = computed(() => {
  const job = confirming.value?.job;
  const label = job ? exportTypeLabel(job.type) : "";
  return confirming.value?.kind === "delete"
    ? {
        title: `Usunąć eksport „${label}”?`,
        description: "Plik eksportu zostanie usunięty i nie będzie można go pobrać. Tego nie da się cofnąć.",
        confirmLabel: "Usuń eksport",
        destructive: true,
      }
    : {
        title: `Anulować eksport „${label}”?`,
        description: "Eksport zostanie przerwany, a jego plik nie powstanie. Możesz go później ponowić.",
        confirmLabel: "Anuluj eksport",
        destructive: false,
      };
});

function openConfirmation(job: ExportJob, kind: "cancel" | "delete"): void {
  confirming.value = { job, kind };
  dialogError.value = null;
  dialogOpen.value = true;
}

async function confirm(): Promise<void> {
  const current = confirming.value;
  if (current === null || acting.value) {
    return;
  }
  acting.value = true;
  dialogError.value = null;
  const result = current.kind === "delete" ? await list.remove(current.job) : await list.cancel(current.job);
  acting.value = false;
  if (result.status === "refreshed" || result.status === "failed") {
    dialogError.value = result.message;
    return;
  }
  notice.value = null;
  toast.success(current.kind === "delete" ? "Eksport usunięty." : "Eksport anulowany.");
  dialogOpen.value = false;
}

// ---- The audit of the downloads (S5), the administrator's ---------------------------------------------------------

const audit = ref<{ job: ExportJob; downloads: ExportDownload[] } | null>(null);
const auditOpen = ref(false);

async function showAudit(job: ExportJob): Promise<void> {
  acting.value = true;
  notice.value = null;
  const result = await list.downloadsOf(job);
  acting.value = false;
  if (result.status !== "audit") {
    await showNotice(result.message);
    return;
  }
  audit.value = { job, downloads: result.downloads };
  auditOpen.value = true;
}

async function onAction(job: ExportJob, key: string, trigger: HTMLElement): Promise<void> {
  if (key === "cancel" || key === "delete") {
    openConfirmation(job, key);
    return;
  }
  if (acting.value) {
    return;
  }
  if (key === "audit") {
    await showAudit(job);
    return;
  }
  acting.value = true;
  notice.value = null;
  const result = key === "download" ? await list.download(job) : await list.repeat(job);
  acting.value = false;
  await afterAction(result, trigger, key === "repeat" ? "Eksport dodany do kolejki." : null);
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      ref="header"
      title="Eksporty"
      :crumbs="[{ label: 'Eksporty' }]"
    />

    <Alert
      v-if="notice"
      ref="noticeAlert"
      data-testid="exports-notice"
      tabindex="-1"
    >
      <AlertDescription>{{ notice }}</AlertDescription>
    </Alert>

    <Card class="gap-0 py-0">
      <ListToolbar
        :filtered="filtered"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
        @clear="list.clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Typ"
            :icon="Layers"
            :empty-value="ALL"
            :model-value="query.type ?? ALL"
            :value-text="typeFilterLabel"
            testid="export-type-filter"
            class="md:w-52"
            @update:model-value="selectType"
          >
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="option in typeOptions"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <ListSelect
            label="Status"
            :icon="CircleDot"
            :empty-value="ALL"
            :model-value="query.status ?? ALL"
            :value-text="statusFilterLabel"
            testid="export-status-filter"
            class="md:w-52"
            @update:model-value="selectStatus"
          >
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="option in STATUS_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <ListSelect
            v-if="seesAll"
            label="Autor"
            :model-value="query.author"
            :value-text="authorLabel ?? ''"
            testid="export-author-filter"
            class="md:w-52"
            @update:model-value="selectAuthor"
          >
            <SelectItem
              v-for="option in AUTHOR_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
        </template>
      </ListToolbar>

      <DataTable
        label="Lista eksportów"
        :columns="columns"
        :rows="items"
        :row-key="(job: ExportJob) => job.id"
        row-testid="export-row"
        error-testid="exports-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-type="{ row }">
          <div class="flex min-w-0 flex-col">
            <span
              data-testid="export-type"
              class="font-bold text-heading"
            >{{ exportTypeLabel(row.type) }}</span>
            <span
              data-testid="export-file-name"
              class="text-xs wrap-anywhere text-muted-foreground"
            >{{ row.fileName }}</span>
          </div>
        </template>
        <template #cell-author="{ row }">
          <span data-testid="export-author">{{ row.staffName }}</span>
        </template>
        <template #cell-createdAt="{ row }">
          <DateTimeCell
            :moment="row.createdAt"
            testid="export-created"
          />
        </template>
        <template #cell-filters="{ row }">
          <span
            data-testid="export-filters"
            class="whitespace-normal wrap-anywhere"
          >{{ filtersOf(row) }}</span>
        </template>
        <template #cell-status="{ row }">
          <div class="flex min-w-0 flex-col items-start gap-1">
            <Badge
              data-testid="export-status"
              :variant="STATUSES[row.status].variant"
            >
              {{ STATUSES[row.status].label }}
            </Badge>
            <span
              v-if="row.status === 'failed' && row.error"
              data-testid="export-error"
              class="text-xs whitespace-normal wrap-anywhere text-status-danger"
            >{{ row.error }}</span>
          </div>
        </template>
        <template #cell-rows="{ row }">
          <span
            data-testid="export-rows"
            class="whitespace-nowrap tabular-nums"
          >{{ rowsOf(row) }}</span>
        </template>
        <template #cell-size="{ row }">
          <span
            data-testid="export-size"
            class="whitespace-nowrap tabular-nums"
          >{{ sizeText(row) }}</span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="nameOf(row)"
            :actions="actionsOf(row)"
            @select="(key, trigger) => onAction(row, key, trigger)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            empty-text="Eksport uruchomisz przyciskiem „Eksportuj CSV” na liście, którą chcesz zapisać."
            @clear="list.clearFilters"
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
      :confirm-label="dialog.confirmLabel"
      :destructive="dialog.destructive"
      :close-on-confirm="false"
      :busy="acting"
      :error="dialogError"
      :fallback-focus="headingElement"
      @confirm="confirm"
    />

    <Dialog v-model:open="auditOpen">
      <DialogContent
        data-testid="export-audit-dialog"
        class="w-[min(32rem,calc(100vw-2rem))]"
      >
        <DialogHeader>
          <DialogTitle>Historia pobrań</DialogTitle>
          <DialogDescription>
            {{ audit ? `Plik ${audit.job.fileName}` : "" }}
          </DialogDescription>
        </DialogHeader>
        <p
          v-if="audit && audit.downloads.length === 0"
          data-testid="export-audit-empty"
        >
          Nikt jeszcze nie pobrał tego pliku.
        </p>
        <ul
          v-else-if="audit"
          class="flex max-h-80 flex-col gap-2 overflow-y-auto"
        >
          <li
            v-for="(entry, index) in audit.downloads"
            :key="index"
            data-testid="export-audit-entry"
            class="flex flex-wrap justify-between gap-x-4 border-b border-separator pb-2 last:border-b-0"
          >
            <span class="font-semibold">{{ entry.staffName }}</span>
            <span class="text-sm text-muted-foreground">
              {{ formatDateTime(entry.at) }}<template v-if="entry.clientIp">, {{ entry.clientIp }}</template>
            </span>
          </li>
        </ul>
      </DialogContent>
    </Dialog>
  </div>
</template>
