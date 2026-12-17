<script setup lang="ts">
import { Ban, Check, CircleDot, FileWarning, History, Layers, Plus, Trash2 } from "lucide-vue-next";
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
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { SelectItem } from "@/components/ui/select";
import { canImportAny, IMPORT_STATUSES as STATUSES, type ImportJob, importTypeLabel, importTypesFor } from "@/csv/csvImport";
import ImportForm from "@/csv/ImportForm.vue";
import { type ImportActionResult, type ImportAuditEntry, type ImportAuthor, isCancellable, isWorking, useImportList } from "@/csv/useImportList";
import { focusAfterAction } from "@/lib/focus";
import { formatDateTime } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";

const list = useImportList();
const { query, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

const auth = useAuthStore();
const seesAll = computed(() => can(auth.staff, "system.transfers.view_all"));
const mayImport = computed(() => canImportAny(auth.staff));

const AUTHOR_OPTIONS: { value: ImportAuthor; label: string }[] = [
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
const typeOptions = computed(() => importTypesFor(auth.staff));
const STATUS_OPTIONS = (Object.keys(STATUSES) as ImportJob["status"][]).map((value) => ({ value, label: STATUSES[value].label }));
// A type from the address outside the options of the role still names itself, so the empty list is explained.
const typeFilterLabel = computed(() => (query.value.type === null ? "Wszystkie" : importTypeLabel(query.value.type)));
const statusFilterLabel = computed(() => (query.value.status === null ? "Wszystkie" : STATUSES[query.value.status].label));

function selectType(value: unknown): void {
  list.setType(typeOptions.value.find((option) => option.value === value)?.value ?? null);
}

function selectStatus(value: unknown): void {
  list.setStatus(STATUS_OPTIONS.find((option) => option.value === value)?.value ?? null);
}

const number = new Intl.NumberFormat("pl-PL", { useGrouping: "always" });
// Before the validation counted anything the counts are not known yet.
const counted = (job: ImportJob) => job.status !== "pending" && job.status !== "validating";
const countOf = (job: ImportJob, value: number) => (counted(job) ? number.format(value) : "—");
// What the run did, apart from the validation: the rows saved and the rows that failed on saving.
const isExecuted = (job: ImportJob) => job.status === "completed" || job.status === "completed_with_errors";
const resultOf = (job: ImportJob) => `Zapisano ${number.format(job.appliedRows)}${job.failedRows > 0 ? ` · błędne ${number.format(job.failedRows)}` : ""}`;
const approvalOf = (job: ImportJob) => `zatwierdził ${job.approvedByName}${job.finishedAt ? ` · zakończono ${formatDateTime(job.finishedAt)}` : ""}`;
const validOf = (job: ImportJob) => job.rows - job.invalidRows;
const nameOf = (job: ImportJob) => `import ${importTypeLabel(job.type)} z ${formatDateTime(job.createdAt)}`;

const columns: ListColumn<ImportJob>[] = [
  { key: "type", header: "Typ", main: true },
  { key: "author", header: "Autor", hideBelow: "lg", text: (job) => job.staffName },
  { key: "createdAt", header: "Data", hideBelow: "md", text: (job) => formatDateTime(job.createdAt) },
  { key: "status", header: "Status" },
  { key: "rows", header: "Wiersze", align: "right", hideBelow: "md", text: (job) => countOf(job, job.rows) },
  { key: "valid", header: "Poprawne", align: "right", hideBelow: "lg", text: (job) => countOf(job, validOf(job)) },
  { key: "invalid", header: "Błędne", align: "right", hideBelow: "md", text: (job) => countOf(job, job.invalidRows) },
  { key: "actions", header: "Akcje", align: "right" },
];

function actionsOf(job: ImportJob): RowAction[] {
  const actions: RowAction[] = [];
  // Approving, cancelling and deleting a job of another author needs its own permission (canManage from the API).
  if (job.canManage && job.status === "awaiting_approval") {
    actions.push({ key: "approve", label: "Zatwierdź", icon: Check, testid: "import-approve" });
  }
  if (job.hasReport) {
    actions.push({ key: "report", label: "Raport błędów", icon: FileWarning, testid: "import-report" });
  }
  if (seesAll.value) {
    actions.push({ key: "audit", label: "Historia operacji", icon: History, testid: "import-audit" });
  }
  if (job.canManage) {
    if (isCancellable(job)) {
      actions.push({ key: "cancel", label: "Anuluj", icon: Ban, testid: "import-cancel" });
    } else {
      actions.push({ key: "delete", label: "Usuń", icon: Trash2, testid: "import-delete" });
    }
  }
  return actions;
}

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const headingElement = computed(() => header.value?.heading ?? null);

const notice = ref<string | null>(null);
const noticeAlert = ref<InstanceType<typeof Alert> | null>(null);
const acting = ref(false);

async function showNotice(message: string): Promise<void> {
  notice.value = message;
  await nextTick();
  (noticeAlert.value?.$el as HTMLElement | undefined)?.focus();
}

// The report comes as an attachment (Content-Disposition of the object), so following the link downloads it.
function startDownload(url: string): void {
  const link = document.createElement("a");
  link.href = url;
  link.hidden = true;
  document.body.append(link);
  link.click();
  link.remove();
}

// ---- „Nowy import” -------------------------------------------------------------------------------------------------

const formOpen = ref(false);
const formTrigger = ref<HTMLElement | null>(null);

function openForm(event: MouseEvent): void {
  formTrigger.value = event.currentTarget as HTMLElement;
  formOpen.value = true;
}

async function onStarted(): Promise<void> {
  notice.value = null;
  toast.success("Plik wysłany. Trwa walidacja – po niej zobaczysz podsumowanie i zatwierdzisz import.");
  await list.refresh();
}

// ---- The confirmations: „Zatwierdź” with the summary of the validation (I3), „Anuluj” and „Usuń” ----------------------

type Kind = "approve" | "cancel" | "delete";
const confirming = ref<{ job: ImportJob; kind: Kind } | null>(null);
const dialogOpen = ref(false);
const dialogError = ref<string | null>(null);

function summaryOf(job: ImportJob): string {
  const parts = [
    `Wiersze: ${number.format(job.rows)}, poprawne: ${number.format(validOf(job))}, błędne: ${number.format(job.invalidRows)}.`,
    job.type === "products" ? `Nowe: ${number.format(job.created)}, zmienione: ${number.format(job.changed)}, bez zmian: ${number.format(job.unchanged)}.` : `Zmienione: ${number.format(job.changed)}, bez zmian: ${number.format(job.unchanged)}.`,
  ];
  if (job.invalidRows > 0) {
    parts.push("Błędne wiersze zostaną pominięte; ich przyczyny są w raporcie błędów.");
  }
  if (validOf(job) === 0) {
    parts.push("Plik nie ma poprawnych wierszy, więc import niczego nie zmieni.");
  }
  return parts.join(" ");
}

const dialog = computed(() => {
  const job = confirming.value?.job;
  const label = job ? importTypeLabel(job.type) : "";
  switch (confirming.value?.kind) {
    case "approve":
      return { title: `Zatwierdzić import „${label}”?`, description: job ? summaryOf(job) : "", confirmLabel: "Zatwierdź import", destructive: false };
    case "delete":
      return { title: `Usunąć import „${label}”?`, description: "Zadanie, jego plik i raport błędów zostaną usunięte. Zmienionych danych to nie cofnie.", confirmLabel: "Usuń import", destructive: true };
    default:
      return { title: `Anulować import „${label}”?`, description: "Import zostanie przerwany. Wiersze, które już zmienił, zostają zmienione.", confirmLabel: "Anuluj import", destructive: false };
  }
});

const SUCCESS: Record<Kind, string> = {
  approve: "Import zatwierdzony. Dane zmieniają się w tle.",
  cancel: "Import anulowany.",
  delete: "Import usunięty.",
};

function openConfirmation(job: ImportJob, kind: Kind): void {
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
  const action = { approve: list.approve, cancel: list.cancel, delete: list.remove }[current.kind];
  const result = await action(current.job);
  acting.value = false;
  if (result.status === "refreshed" || result.status === "failed") {
    dialogError.value = result.message;
    return;
  }
  notice.value = null;
  toast.success(SUCCESS[current.kind]);
  dialogOpen.value = false;
}

async function afterReport(result: ImportActionResult, trigger: HTMLElement): Promise<void> {
  if (result.status === "download") {
    startDownload(result.url);
    return;
  }
  if (result.status === "refreshed" || result.status === "failed") {
    await showNotice(result.message);
    return;
  }
  await nextTick();
  focusAfterAction(trigger, headingElement.value);
}

// ---- The operations on the files of a job (S5), the administrator's ------------------------------------------------

const AUDIT_KINDS: Record<ImportAuditEntry["kind"], string> = {
  upload: "Wysłanie pliku rozpoczęte",
  upload_completed: "Plik wysłany",
  upload_cancelled: "Wysyłanie anulowane",
  errors: "Pobranie raportu błędów",
};
const audit = ref<{ job: ImportJob; entries: ImportAuditEntry[] } | null>(null);
const auditOpen = ref(false);

async function showAudit(job: ImportJob): Promise<void> {
  acting.value = true;
  notice.value = null;
  const result = await list.auditOf(job);
  acting.value = false;
  if (result.status !== "audit") {
    await showNotice(result.message);
    return;
  }
  audit.value = { job, entries: result.entries };
  auditOpen.value = true;
}

async function onAction(job: ImportJob, key: string, trigger: HTMLElement): Promise<void> {
  if (key === "approve" || key === "cancel" || key === "delete") {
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
  const result = await list.report(job);
  acting.value = false;
  await afterReport(result, trigger);
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      ref="header"
      title="Importy"
      :crumbs="[{ label: 'Importy' }]"
    />

    <Alert
      v-if="notice"
      ref="noticeAlert"
      data-testid="imports-notice"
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
            testid="import-type-filter"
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
            testid="import-status-filter"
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
            testid="import-author-filter"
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
        <template
          v-if="mayImport"
          #actions
        >
          <Button
            type="button"
            data-testid="import-new"
            @click="openForm"
          >
            <Plus aria-hidden="true" />
            Nowy import
          </Button>
        </template>
      </ListToolbar>

      <DataTable
        label="Lista importów"
        :columns="columns"
        :rows="items"
        :row-key="(job: ImportJob) => job.id"
        row-testid="import-row"
        error-testid="imports-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-type="{ row }">
          <div class="flex min-w-0 flex-col">
            <span
              data-testid="import-row-type"
              class="font-bold text-heading"
            >{{ importTypeLabel(row.type) }}</span>
            <span
              data-testid="import-file-name"
              class="text-xs wrap-anywhere text-muted-foreground"
            >{{ row.fileName }}</span>
          </div>
        </template>
        <template #cell-author="{ row }">
          <span data-testid="import-author">{{ row.staffName }}</span>
        </template>
        <template #cell-createdAt="{ row }">
          <DateTimeCell
            :moment="row.createdAt"
            testid="import-created"
          />
        </template>
        <template #cell-status="{ row }">
          <div class="flex min-w-0 flex-col items-start gap-1">
            <Badge
              data-testid="import-status"
              :variant="STATUSES[row.status].variant"
            >
              {{ STATUSES[row.status].label }}
            </Badge>
            <span
              v-if="isWorking(row)"
              data-testid="import-progress"
              class="text-xs tabular-nums text-muted-foreground"
            >{{ row.progress }}%</span>
            <span
              v-if="isExecuted(row)"
              data-testid="import-result"
              class="text-xs whitespace-normal text-muted-foreground"
            >{{ resultOf(row) }}</span>
            <span
              v-if="isExecuted(row) && row.approvedByName"
              data-testid="import-approval"
              class="text-xs whitespace-normal wrap-anywhere text-muted-foreground"
            >{{ approvalOf(row) }}</span>
            <span
              v-if="row.error"
              data-testid="import-error"
              class="text-xs whitespace-normal wrap-anywhere text-status-danger"
            >{{ row.error }}</span>
          </div>
        </template>
        <template #cell-rows="{ row }">
          <span
            data-testid="import-rows"
            class="whitespace-nowrap tabular-nums"
          >{{ countOf(row, row.rows) }}</span>
        </template>
        <template #cell-valid="{ row }">
          <span
            data-testid="import-valid"
            class="whitespace-nowrap tabular-nums"
          >{{ countOf(row, validOf(row)) }}</span>
        </template>
        <template #cell-invalid="{ row }">
          <span
            data-testid="import-invalid"
            class="whitespace-nowrap tabular-nums"
          >{{ countOf(row, row.invalidRows) }}</span>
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
            empty-text="Nie ma jeszcze importów. Dodasz je przyciskiem „Nowy import”."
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

    <ImportForm
      v-model:open="formOpen"
      :staff="auth.staff"
      :return-focus-to="formTrigger"
      :fallback-focus="headingElement"
      @started="onStarted"
    />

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
        data-testid="import-audit-dialog"
        class="w-[min(32rem,calc(100vw-2rem))]"
      >
        <DialogHeader>
          <DialogTitle>Historia operacji</DialogTitle>
          <DialogDescription>
            {{ audit ? `Plik ${audit.job.fileName}` : "" }}
          </DialogDescription>
        </DialogHeader>
        <p
          v-if="audit && audit.entries.length === 0"
          data-testid="import-audit-empty"
        >
          Na plikach tego importu nie było jeszcze operacji.
        </p>
        <ul
          v-else-if="audit"
          class="flex max-h-80 flex-col gap-2 overflow-y-auto"
        >
          <li
            v-for="(entry, index) in audit.entries"
            :key="index"
            data-testid="import-audit-entry"
            class="flex flex-col gap-0.5 border-b border-separator pb-2 last:border-b-0"
          >
            <span class="font-semibold">{{ AUDIT_KINDS[entry.kind] }}</span>
            <span class="text-sm text-muted-foreground">
              {{ entry.staffName }} {{ formatDateTime(entry.at) }}<template v-if="entry.clientIp">, {{ entry.clientIp }}</template>
            </span>
          </li>
        </ul>
      </DialogContent>
    </Dialog>
  </div>
</template>
