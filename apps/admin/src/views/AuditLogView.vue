<script setup lang="ts">
import { useMediaQuery } from "@vueuse/core";
import { Eye, X } from "lucide-vue-next";
import { computed, nextTick, onBeforeUnmount, ref, watch } from "vue";
import AuditActorFilter from "@/audit/AuditActorFilter.vue";
import { actionLabel, ACTIONS, RESOURCE_TYPES, resourceTypeLabel } from "@/audit/labels";
import { type AuditEntry, auditFieldRows, auditValueText, EMPTY_MESSAGE, PER_PAGE_OPTIONS, readAuditEntry, useAuditLog } from "@/audit/useAuditLog";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import DateTimeCell from "@/components/list/DateTimeCell.vue";
import DayRangeFilter from "@/components/list/DayRangeFilter.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { SelectItem } from "@/components/ui/select";
import { can } from "@/auth/permissions";
import { canExport } from "@/csv/csvExport";
import { focusAfterAction } from "@/lib/focus";
import { formatDateTime } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";

/**
 * „Dziennik zmian” (docs/features/audit-log/spec.md, „Odczyt”): the changes made in the panel and by the jobs of the shop,
 * newest first, with the filters of the actor, the resource, the action and the days in the address. A click on the name
 * of an actor or of a resource filters by it; the window of an entry shows who, how and what changed (field, before,
 * after). The screen only reads: it has no action that writes.
 */
const auth = useAuthStore();
const tableLayout = useMediaQuery("(min-width: 640px)");
const list = useAuditLog();
const { query, filtered, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

const ALL = "all";

/** The options of a filter: the ones the panel knows, and the value of the address when it is none of them. */
function optionsOf(names: Record<string, string>, current: string | null, label: (value: string) => string): { value: string; label: string }[] {
  const known = Object.entries(names).map(([value, name]) => ({ value, label: name }));
  return current === null || Object.hasOwn(names, current) ? known : [...known, { value: current, label: label(current) }];
}

const typeOptions = computed(() => optionsOf(RESOURCE_TYPES, query.value.resourceType, resourceTypeLabel));
const actionOptions = computed(() => optionsOf(ACTIONS, query.value.action, actionLabel));
const typeText = computed(() => (query.value.resourceType === null ? "Wszystkie" : resourceTypeLabel(query.value.resourceType)));
const actionText = computed(() => (query.value.action === null ? "Wszystkie" : actionLabel(query.value.action)));

function selectType(value: unknown): void {
  list.setResource(value === ALL || typeof value !== "string" ? null : value);
}

// The id of one resource of the chosen type, typed (also of a resource that no longer exists) or set by a click on a row.
const resourceIdField = ref(query.value.resourceId ?? "");
watch(
  () => query.value.resourceId,
  (id) => {
    resourceIdField.value = id ?? "";
  },
);

function applyResourceId(): void {
  const id = resourceIdField.value.trim();
  if (query.value.resourceType !== null && (id === "" ? null : id) !== query.value.resourceId) {
    list.setResource(query.value.resourceType, id === "" ? null : id);
  }
}

function selectAction(value: unknown): void {
  list.setAction(value === ALL || typeof value !== "string" ? null : value);
}

const resourceName = (entry: AuditEntry) => entry.resourceLabel ?? entry.resourceId;

const columns = computed<ListColumn<AuditEntry>[]>(() => [
  { key: "occurredAt", header: "Czas", main: true },
  { key: "actor", header: "Aktor" },
  { key: "resource", header: "Zasób" },
  { key: "action", header: "Czynność", hideBelow: "md", text: (entry) => actionLabel(entry.action) },
  { key: "actions", header: "Akcje", align: "right" },
]);

const header = ref<InstanceType<typeof PageHeader> | null>(null);

// ---- The window of an entry ---------------------------------------------------------------------------------------

const DIALOG_CLASS = "max-h-[calc(100dvh-2rem)] max-w-none overflow-y-auto sm:max-w-none w-[min(48rem,calc(100vw-2rem))]";
const VIEW_LABEL = "Zobacz szczegóły";
const actionsOf = (): RowAction[] => [{ key: "view", label: VIEW_LABEL, icon: Eye, testid: "audit-view" }];

const dialogOpen = ref(false);
// The entry of the row; it stays after the window closes, so that the title does not go empty while it fades.
const selected = ref<AuditEntry | null>(null);
const detail = ref<AuditEntry | null>(null);
const detailLoading = ref(false);
const detailError = ref<string | null>(null);
// Counts the openings and closings: an answer reaches only the window it was asked for.
let session = 0;
let opener: HTMLElement | null = null;
let controller: AbortController | null = null;

const fields = computed(() => (detail.value === null ? [] : auditFieldRows(detail.value.before, detail.value.after)));
const summaryRows = computed(() => Object.entries(detail.value?.summary ?? {}).map(([field, value]) => ({ field, value: auditValueText(value) })));

async function openDetail(entry: AuditEntry, trigger: HTMLElement): Promise<void> {
  session++;
  const mine = session;
  controller?.abort();
  controller = new AbortController();
  opener = trigger;
  selected.value = entry;
  detail.value = null;
  detailError.value = null;
  detailLoading.value = true;
  dialogOpen.value = true;
  const result = await readAuditEntry(entry.id, controller.signal);
  if (mine !== session) {
    return;
  }
  detailLoading.value = false;
  if ("entry" in result) {
    detail.value = result.entry;
  } else {
    detailError.value = result.error;
  }
}

function closeDetail(): void {
  session++;
  controller?.abort();
  controller = null;
  dialogOpen.value = false;
}

function onOpenChange(open: boolean): void {
  if (!open) {
    closeDetail();
  }
}

// Back to the button that opened the window, and to the H1 when its row is gone (the filter changed), never to the body.
function onCloseAutoFocus(event: Event): void {
  event.preventDefault();
  const trigger = opener;
  opener = null;
  void nextTick(() => focusAfterAction(trigger, header.value?.heading ?? null));
}

onBeforeUnmount(() => controller?.abort());

function filterByActor(entry: AuditEntry): void {
  if (entry.actorId) {
    list.setActor(entry.actorId, entry.actorName);
    closeDetail();
  }
}

function filterByResource(entry: AuditEntry): void {
  list.setResource(entry.resourceType, entry.resourceId);
  closeDetail();
}

const LINK_CLASS = "rounded-sm text-left font-bold break-words text-heading hover:underline";
const actorChip = computed(() => (query.value.actorId === null ? null : (list.actorName.value ?? query.value.actorId)));
const resourceChip = computed(() => (query.value.resourceType === null || query.value.resourceId === null ? null : `${resourceTypeLabel(query.value.resourceType)} ${query.value.resourceId}`));
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      ref="header"
      title="Dziennik zmian"
      :crumbs="[{ label: 'System' }, { label: 'Dziennik zmian' }]"
    />
    <p
      data-testid="audit-description"
      class="-mt-3 text-sm text-muted-foreground"
    >
      Zmiany wykonane w panelu i przez zadania sklepu, od najnowszych. Wybierz aktora albo zasób w filtrach albo kliknij go w wierszu, żeby zobaczyć tylko jego zmiany.
    </p>

    <Card class="gap-0 py-0">
      <ListToolbar
        :filtered="filtered"
        :filter-count="list.filterCount.value"
        :per-page="query.perPage"
        :per-page-options="PER_PAGE_OPTIONS"
        @update:per-page="list.setPerPage"
        @clear="list.clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Typ zasobu"
            :model-value="query.resourceType ?? ALL"
            :value-text="typeText"
            testid="type-filter"
            class="md:w-60"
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
          <div
            class="flex min-h-9.25 items-center gap-1.5 rounded-md border border-input-border bg-card px-3 py-1 has-[input:disabled]:opacity-50 has-[input:focus-visible]:outline-2 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-ring md:w-56"
          >
            <label
              for="audit-resource-id"
              class="shrink-0 text-sm text-muted-foreground"
            >ID zasobu:</label>
            <input
              id="audit-resource-id"
              v-model="resourceIdField"
              data-testid="resource-id-filter"
              :placeholder="query.resourceType === null ? 'wybierz typ' : 'dowolny'"
              maxlength="100"
              autocomplete="off"
              :disabled="query.resourceType === null"
              class="min-w-16 flex-1 bg-transparent py-1 text-sm text-foreground placeholder:text-muted-foreground focus-visible:outline-none disabled:cursor-not-allowed"
              @keydown.enter.prevent="applyResourceId"
              @blur="applyResourceId"
            >
          </div>
          <AuditActorFilter
            :search-staff="can(auth.staff, 'staff.view')"
            class="md:w-64"
            @select="list.setActor"
          />
          <ListSelect
            label="Czynność"
            :model-value="query.action ?? ALL"
            :value-text="actionText"
            testid="action-filter"
            class="md:w-60"
            @update:model-value="selectAction"
          >
            <SelectItem :value="ALL">
              Wszystkie
            </SelectItem>
            <SelectItem
              v-for="option in actionOptions"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
          <DayRangeFilter
            :preset="list.dayPreset.value"
            :from="list.fromField.value"
            :to="list.toField.value"
            :bounds="list.dayBounds.value"
            :error="list.rangeError.value"
            legend="Własny zakres dat zmiany"
            @update:preset="list.selectDayPreset"
            @update:from="list.setFrom"
            @update:to="list.setTo"
          />
        </template>
        <template #actions>
          <CsvExportButton
            v-if="canExport(auth.staff, 'audit') && !forbidden"
            type="audit"
            :filters="list.exportFilters"
          />
        </template>
      </ListToolbar>

      <!-- The chosen actor and resource, each removable with one click. -->
      <ul
        v-if="actorChip !== null || resourceChip !== null"
        aria-label="Aktywne filtry"
        data-testid="audit-chips"
        class="flex flex-wrap items-center gap-2 border-b border-dashed border-separator px-5 py-3"
      >
        <li v-if="actorChip !== null">
          <Button
            type="button"
            variant="secondary"
            size="sm"
            data-testid="actor-chip"
            :aria-label="`Usuń filtr aktora: ${actorChip}`"
            @click="list.clearActor"
          >
            Aktor: {{ actorChip }}
            <X aria-hidden="true" />
          </Button>
        </li>
        <li v-if="resourceChip !== null">
          <Button
            type="button"
            variant="secondary"
            size="sm"
            data-testid="resource-chip"
            :aria-label="`Usuń filtr zasobu: ${resourceChip}`"
            @click="list.setResource(query.resourceType)"
          >
            Zasób: {{ resourceChip }}
            <X aria-hidden="true" />
          </Button>
        </li>
      </ul>

      <DataTable
        label="Dziennik zmian"
        :cards="!tableLayout"
        :columns="columns"
        :rows="items"
        :row-key="(entry: AuditEntry) => entry.id"
        row-testid="audit-row"
        error-testid="audit-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-occurredAt="{ row }">
          <DateTimeCell
            testid="audit-time"
            :moment="row.occurredAt"
          />
        </template>
        <template #cell-actor="{ row }">
          <button
            v-if="row.actorId"
            type="button"
            data-testid="audit-actor"
            :class="LINK_CLASS"
            :aria-label="`Pokaż zmiany aktora: ${row.actorName}`"
            @click="list.setActor(row.actorId, row.actorName)"
          >
            {{ row.actorName }}
          </button>
          <span
            v-else
            data-testid="audit-actor"
          >{{ row.actorName }}</span>
        </template>
        <template #cell-resource="{ row }">
          <button
            type="button"
            data-testid="audit-resource"
            :class="LINK_CLASS"
            :aria-label="`Pokaż zmiany zasobu: ${resourceName(row)}`"
            @click="list.setResource(row.resourceType, row.resourceId)"
          >
            {{ resourceName(row) }}
          </button>
          <span
            data-testid="audit-resource-type"
            class="block text-xs text-muted-foreground"
          >{{ resourceTypeLabel(row.resourceType) }}</span>
        </template>
        <template #cell-action="{ row }">
          <span data-testid="audit-action">{{ actionLabel(row.action) }}</span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="`${actionLabel(row.action)}, ${resourceName(row)}`"
            :actions="actionsOf()"
            @select="(_key, trigger) => openDetail(row, trigger)"
          />
        </template>
        <template #card="{ row }">
          <div class="flex flex-col gap-2">
            <div class="flex items-start justify-between gap-3">
              <span class="min-w-0">
                <button
                  type="button"
                  data-testid="audit-resource"
                  :class="LINK_CLASS"
                  :aria-label="`Pokaż zmiany zasobu: ${resourceName(row)}`"
                  @click="list.setResource(row.resourceType, row.resourceId)"
                >
                  {{ resourceName(row) }}
                </button>
                <span
                  data-testid="audit-resource-type"
                  class="block text-xs text-muted-foreground"
                >{{ resourceTypeLabel(row.resourceType) }}</span>
              </span>
              <span
                data-testid="audit-action"
                class="text-sm"
              >{{ actionLabel(row.action) }}</span>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-t border-separator pt-2 text-sm">
              <button
                v-if="row.actorId"
                type="button"
                data-testid="audit-actor"
                :class="LINK_CLASS"
                :aria-label="`Pokaż zmiany aktora: ${row.actorName}`"
                @click="list.setActor(row.actorId, row.actorName)"
              >
                {{ row.actorName }}
              </button>
              <span
                v-else
                data-testid="audit-actor"
              >{{ row.actorName }}</span>
              <span
                data-testid="audit-time"
                class="text-xs text-muted-foreground"
              >{{ formatDateTime(row.occurredAt) }}</span>
            </div>
            <div class="flex justify-end">
              <RowActions
                :name="`${actionLabel(row.action)}, ${resourceName(row)}`"
                :actions="actionsOf()"
                @select="(_key, trigger) => openDetail(row, trigger)"
              />
            </div>
          </div>
        </template>
        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            :empty-text="EMPTY_MESSAGE"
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

    <Dialog
      :open="dialogOpen"
      @update:open="onOpenChange"
    >
      <DialogContent
        data-testid="audit-dialog"
        :class="DIALOG_CLASS"
        @close-auto-focus="onCloseAutoFocus"
      >
        <DialogHeader>
          <DialogTitle>{{ selected ? `${actionLabel(selected.action)}: ${resourceName(selected)}` : "Szczegóły zmiany" }}</DialogTitle>
          <DialogDescription>
            {{ selected ? `${resourceTypeLabel(selected.resourceType)}, ${formatDateTime(selected.occurredAt)}` : "" }}
          </DialogDescription>
        </DialogHeader>

        <p
          role="status"
          data-testid="audit-detail-status"
          class="text-sm text-muted-foreground empty:hidden"
        >
          {{ detailLoading ? "Wczytuję szczegóły…" : "" }}
        </p>
        <Alert
          v-if="detailError"
          role="alert"
          variant="destructive"
          data-testid="audit-detail-error"
        >
          <AlertDescription>{{ detailError }}</AlertDescription>
        </Alert>

        <template v-if="detail">
          <dl
            data-testid="audit-meta"
            class="grid grid-cols-1 gap-x-4 gap-y-2 text-sm sm:grid-cols-[auto_1fr]"
          >
            <dt class="text-muted-foreground">
              Aktor
            </dt>
            <dd class="min-w-0 break-words">
              <button
                v-if="detail.actorId"
                type="button"
                data-testid="detail-actor"
                :class="LINK_CLASS"
                :aria-label="`Pokaż zmiany aktora: ${detail.actorName}`"
                @click="filterByActor(detail)"
              >
                {{ detail.actorName }}
              </button>
              <span v-else>{{ detail.actorName }}</span>
              <span
                v-if="detail.actorSuperAdmin"
                class="text-xs text-muted-foreground"
              > (superadministrator)</span>
            </dd>
            <dt class="text-muted-foreground">
              Zasób
            </dt>
            <dd class="min-w-0 break-words">
              <button
                type="button"
                data-testid="detail-resource"
                :class="LINK_CLASS"
                :aria-label="`Pokaż zmiany zasobu: ${resourceName(detail)}`"
                @click="filterByResource(detail)"
              >
                {{ resourceName(detail) }}
              </button>
              <span class="block text-xs text-muted-foreground">{{ resourceTypeLabel(detail.resourceType) }}, {{ detail.resourceId }}</span>
            </dd>
            <dt class="text-muted-foreground">
              Czas
            </dt>
            <dd>{{ formatDateTime(detail.occurredAt) }}</dd>
            <dt class="text-muted-foreground">
              Uprawnienie
            </dt>
            <dd class="break-all">
              {{ detail.permission ?? "—" }}
            </dd>
            <dt class="text-muted-foreground">
              Trasa
            </dt>
            <dd class="break-all">
              {{ detail.route ?? "—" }}
            </dd>
            <dt class="text-muted-foreground">
              Adres IP
            </dt>
            <dd class="break-all">
              {{ detail.clientIp ?? "—" }}
            </dd>
            <dt class="text-muted-foreground">
              Identyfikator korelacji
            </dt>
            <dd class="font-mono text-xs break-all">
              {{ detail.correlationId ?? "—" }}
            </dd>
          </dl>

          <div
            v-if="fields.length > 0"
            class="relative overflow-x-auto"
          >
            <table
              data-testid="audit-fields"
              class="w-full text-left text-sm"
            >
              <caption class="sr-only">
                Zmienione pola: wartość przed i po zmianie
              </caption>
              <thead>
                <tr class="border-b border-separator text-muted-foreground">
                  <th
                    scope="col"
                    class="py-2 pr-3 font-medium"
                  >
                    Pole
                  </th>
                  <th
                    scope="col"
                    class="py-2 pr-3 font-medium"
                  >
                    Przed
                  </th>
                  <th
                    scope="col"
                    class="py-2 font-medium"
                  >
                    Po
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in fields"
                  :key="row.field"
                  data-testid="audit-field"
                  class="border-b border-separator align-top last:border-0"
                >
                  <th
                    scope="row"
                    class="py-2 pr-3 font-mono text-xs font-medium break-all"
                  >
                    {{ row.field }}
                  </th>
                  <td
                    data-testid="field-before"
                    class="py-2 pr-3 break-words whitespace-pre-wrap"
                  >
                    {{ row.before ?? "—" }}
                  </td>
                  <td
                    data-testid="field-after"
                    class="py-2 break-words whitespace-pre-wrap"
                  >
                    {{ row.after ?? "—" }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <p
            v-else
            data-testid="audit-no-fields"
            class="text-sm text-muted-foreground"
          >
            Ta czynność nie zapisała wartości pól.
          </p>

          <section
            v-if="summaryRows.length > 0"
            aria-labelledby="audit-summary-title"
            data-testid="audit-summary"
          >
            <h3
              id="audit-summary-title"
              class="mb-2 text-sm font-semibold text-heading"
            >
              Podsumowanie
            </h3>
            <dl class="grid grid-cols-1 gap-x-4 gap-y-1 text-sm sm:grid-cols-[auto_1fr]">
              <template
                v-for="row in summaryRows"
                :key="row.field"
              >
                <dt class="font-mono text-xs break-all text-muted-foreground">
                  {{ row.field }}
                </dt>
                <dd class="break-words whitespace-pre-wrap">
                  {{ row.value }}
                </dd>
              </template>
            </dl>
          </section>
        </template>

        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            data-testid="audit-close"
            @click="closeDetail()"
          >
            Zamknij
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </div>
</template>
