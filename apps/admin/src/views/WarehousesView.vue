<script setup lang="ts">
import { Pencil, Plus } from "lucide-vue-next";
import { computed, ref } from "vue";
import { toast } from "vue-sonner";
import { canManageWarehouses } from "@/auth/permissions";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { canExport, type ExportFilters } from "@/csv/csvExport";
import { type Warehouse, warehouseLabel } from "@/inventory/warehouses";
import { useAuthStore } from "@/stores/auth";
import WarehouseFormDialog, { type WarehouseDraft } from "@/warehouses/WarehouseFormDialog.vue";
import { useWarehouseScreen } from "@/warehouses/useWarehouseScreen";

// Every warehouse in one answer (at most 500), in the order of the API: by priority, then by code.
const screen = useWarehouseScreen();
const { items, loading, loaded, error } = screen;

// Only hides the actions: the API checks the permission. The roles come from /api/v1/admin/me.
const auth = useAuthStore();
const canManage = computed(() => canManageWarehouses(auth.staff));
// „Eksportuj CSV” of the whole list: it has neither filters nor a search.
const noFilters = (): ExportFilters => ({});

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const headingElement = computed<HTMLElement | null>(() => header.value?.heading ?? null);

// The column of the actions only for those who may change a warehouse (the roles may arrive after the screen).
const columns = computed<ListColumn<Warehouse>[]>(() => [
  { key: "code", header: "Kod" },
  { key: "name", header: "Nazwa", main: true },
  { key: "location", header: "Lokalizacja", hideBelow: "lg", text: (warehouse) => locationOf(warehouse) ?? "—" },
  { key: "contact", header: "Kontakt", hideBelow: "lg", text: (warehouse) => [warehouse.contactPerson, warehouse.email, warehouse.phone].filter(Boolean).join(", ") || "—" },
  { key: "priority", header: "Priorytet", align: "right", hideBelow: "md", text: (warehouse) => String(warehouse.priority) },
  ...(canManage.value ? [{ key: "actions", header: "Akcje", align: "right" as const }] : []),
]);

/** The address of a warehouse on one line (street, postal code and city), null when it has none. */
function locationOf(warehouse: Warehouse): string | null {
  const place = [warehouse.postalCode, warehouse.city].filter(Boolean).join(" ");
  return [warehouse.street, place].filter(Boolean).join(", ") || null;
}

const EDIT: RowAction[] = [{ key: "edit", label: "Edytuj", icon: Pencil }];

// What the window is about; kept after it closes so that its text does not change while it fades out.
const editing = ref<Warehouse | null>(null);
const dialogOpen = ref(false);
const opener = ref<HTMLElement | null>(null);

const mode = computed(() => (editing.value === null ? "create" : "edit"));
const initial = computed<WarehouseDraft>(() => {
  const warehouse = editing.value;
  return {
    code: warehouse?.code ?? "",
    name: warehouse?.name ?? "",
    priority: warehouse === null ? "" : String(warehouse.priority),
    street: warehouse?.street ?? "",
    postalCode: warehouse?.postalCode ?? "",
    city: warehouse?.city ?? "",
    contactPerson: warehouse?.contactPerson ?? "",
    email: warehouse?.email ?? "",
    phone: warehouse?.phone ?? "",
  };
});

function openAdd(event: MouseEvent) {
  opener.value = event.currentTarget as HTMLElement;
  editing.value = null;
  dialogOpen.value = true;
}

function openEdit(warehouse: Warehouse, trigger: HTMLElement) {
  opener.value = trigger;
  editing.value = warehouse;
  dialogOpen.value = true;
}

function onSaved(message: string) {
  toast.success(message);
}

function submit(draft: Parameters<typeof screen.create>[0]) {
  const current = editing.value;
  return current === null ? screen.create(draft) : screen.revise(current.warehouseId, current.version, draft);
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      title="Magazyny"
      :crumbs="[{ label: 'Sklep' }, { label: 'Katalog' }, { label: 'Magazyny' }]"
    />

    <Card class="gap-0 py-0">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-separator px-4 py-3">
        <p class="min-w-0 flex-1 basis-64 text-sm text-muted-foreground">
          Wysyłka pobiera sztuki z magazynów według priorytetu (najpierw najniższy), a przy równym priorytecie według kodu.
        </p>
        <div class="flex flex-wrap items-start gap-2">
          <CsvExportButton
            v-if="canExport(auth.staff, 'warehouses')"
            type="warehouses"
            :filters="noFilters"
          />
          <Button
            v-if="canManage"
            type="button"
            data-testid="add-warehouse"
            @click="openAdd"
          >
            <Plus aria-hidden="true" />
            Dodaj magazyn
          </Button>
        </div>
      </div>

      <DataTable
        label="Lista magazynów"
        :columns="columns"
        :rows="items"
        :row-key="(warehouse: Warehouse) => warehouse.warehouseId"
        row-testid="warehouse-row"
        error-testid="warehouses-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="false"
        :retry="screen.load"
      >
        <template #cell-code="{ row }">
          <span
            data-testid="warehouse-code"
            class="font-bold break-all text-heading"
          >{{ row.code }}</span>
        </template>
        <template #cell-name="{ row }">
          <span
            data-testid="warehouse-name"
            class="wrap-anywhere"
          >{{ row.name }}</span>
        </template>
        <template #cell-location="{ row }">
          <span
            data-testid="warehouse-location"
            class="break-words"
          >{{ locationOf(row) ?? "—" }}</span>
        </template>
        <template #cell-contact="{ row }">
          <span
            v-if="row.contactPerson || row.email || row.phone"
            data-testid="warehouse-contact"
            class="flex flex-col"
          >
            <span
              v-if="row.contactPerson"
              class="font-medium text-heading"
            >{{ row.contactPerson }}</span>
            <span
              v-if="row.email"
              class="text-xs break-all text-muted-foreground"
            >{{ row.email }}</span>
            <span
              v-if="row.phone"
              class="text-xs text-muted-foreground"
            >{{ row.phone }}</span>
          </span>
          <span
            v-else
            data-testid="warehouse-contact"
          >—</span>
        </template>
        <template #cell-priority="{ row }">
          <span
            data-testid="warehouse-priority"
            class="tabular-nums"
          >{{ row.priority }}</span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="warehouseLabel(row)"
            :actions="EDIT"
            @select="(_key: string, trigger: HTMLElement) => openEdit(row, trigger)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="false"
            empty-text="Nie ma jeszcze żadnych magazynów."
          >
            <template
              v-if="canManage"
              #action
            >
              <Button
                type="button"
                data-testid="empty-add-warehouse"
                @click="openAdd"
              >
                <Plus aria-hidden="true" />
                Dodaj magazyn
              </Button>
            </template>
          </ListEmpty>
        </template>
      </DataTable>
    </Card>

    <WarehouseFormDialog
      v-model:open="dialogOpen"
      :mode="mode"
      :subject="editing === null ? '' : warehouseLabel(editing)"
      :initial="initial"
      :submit="submit"
      :return-focus-to="opener"
      :fallback-focus="headingElement"
      @saved="onSaved"
    />
  </div>
</template>
