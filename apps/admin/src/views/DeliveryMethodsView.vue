<script setup lang="ts">
import { Pencil, Plus } from "lucide-vue-next";
import { computed } from "vue";
import { RouterLink } from "vue-router";
import { can } from "@/auth/permissions";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { type DeliveryMethodItem, EMPTY_MESSAGE, useDeliveryMethodList } from "@/delivery/useDeliveryMethodList";
import { formatMoney } from "@/prices/format";
import { CURRENCY } from "@/promotions/format";
import { useAuthStore } from "@/stores/auth";

const list = useDeliveryMethodList();
const auth = useAuthStore();
// The staff who only see the methods get the list without „Dodaj metodę”, the actions and the links to the form.
const canManage = computed(() => can(auth.staff, "system.delivery_methods.manage"));
const { items, loading, loaded, error, forbidden } = list;

const priceOf = (method: DeliveryMethodItem) => formatMoney(method.priceGross, CURRENCY);
const freeFromOf = (method: DeliveryMethodItem) => (method.freeFromGross === null ? "—" : formatMoney(method.freeFromGross, CURRENCY));

const KIND_LABELS: Record<DeliveryMethodItem["kind"], string> = { courier: "Kurier", pickup_point: "Odbiór w punkcie" };

const columns = computed<ListColumn<DeliveryMethodItem>[]>(() => [
  { key: "name", header: "Nazwa", main: true },
  { key: "kind", header: "Rodzaj", hideBelow: "lg", text: (method) => KIND_LABELS[method.kind] },
  { key: "price", header: "Cena", align: "right" },
  { key: "freeFrom", header: "Darmowa od", hideBelow: "lg", align: "right", text: freeFromOf },
  { key: "position", header: "Kolejność", hideBelow: "lg", align: "right", text: (method) => String(method.position) },
  { key: "status", header: "Status" },
  ...(canManage.value ? [{ key: "actions", header: "Akcje", align: "right" as const }] : []),
]);

// An inactive method is shown in a muted tone, below the active ones (the order is the API's).
const tone = (method: DeliveryMethodItem) => (method.active ? "" : "text-muted-foreground");

const actionsOf = (method: DeliveryMethodItem): RowAction[] => [
  { key: "edit", label: "Edytuj", icon: Pencil, to: { name: "delivery-method", params: { id: method.id } } },
];
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      title="Metody dostawy"
      :crumbs="[{ label: 'System' }, { label: 'Metody dostawy' }]"
    />

    <Card class="gap-0 py-0">
      <div
        v-if="!forbidden && canManage"
        class="flex flex-wrap items-center justify-end gap-x-4 gap-y-2 border-b border-separator px-4 py-3"
      >
        <div class="flex flex-wrap items-start gap-2">
          <Button as-child>
            <RouterLink
              data-testid="add-delivery-method"
              :to="{ name: 'delivery-method-new' }"
            >
              <Plus aria-hidden="true" />
              Dodaj metodę
            </RouterLink>
          </Button>
        </div>
      </div>

      <DataTable
        label="Lista metod dostawy"
        :columns="columns"
        :rows="items"
        :row-key="(method: DeliveryMethodItem) => method.id"
        row-testid="delivery-row"
        error-testid="delivery-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #cell-name="{ row }">
          <RouterLink
            v-if="canManage"
            data-testid="method-link"
            class="rounded-sm font-bold break-words hover:underline"
            :class="row.active ? 'text-heading' : 'text-muted-foreground'"
            :to="{ name: 'delivery-method', params: { id: row.id } }"
          >
            {{ row.name }}
          </RouterLink>
          <span
            v-else
            data-testid="method-name"
            class="font-bold break-words"
            :class="row.active ? 'text-heading' : 'text-muted-foreground'"
          >{{ row.name }}</span>
        </template>
        <template #cell-kind="{ row }">
          <span
            data-testid="method-kind"
            :class="tone(row)"
          >{{ KIND_LABELS[row.kind] }}</span>
        </template>
        <template #cell-price="{ row }">
          <span
            data-testid="method-price"
            class="tabular-nums"
            :class="tone(row)"
          >{{ priceOf(row) }}</span>
        </template>
        <template #cell-freeFrom="{ row }">
          <span
            data-testid="method-free-from"
            class="tabular-nums"
            :class="tone(row)"
          >{{ freeFromOf(row) }}</span>
        </template>
        <template #cell-position="{ row }">
          <span
            data-testid="method-position"
            class="tabular-nums"
            :class="tone(row)"
          >{{ row.position }}</span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="method-status"
            :variant="row.active ? 'success' : 'neutral'"
          >
            {{ row.active ? "Aktywna" : "Nieaktywna" }}
          </Badge>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.name"
            :actions="actionsOf(row)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="false"
            :empty-text="EMPTY_MESSAGE"
          >
            <template
              v-if="canManage"
              #action
            >
              <Button as-child>
                <RouterLink
                  data-testid="empty-add-delivery-method"
                  :to="{ name: 'delivery-method-new' }"
                >
                  <Plus aria-hidden="true" />
                  Dodaj metodę
                </RouterLink>
              </Button>
            </template>
          </ListEmpty>
        </template>
      </DataTable>
    </Card>
  </div>
</template>
