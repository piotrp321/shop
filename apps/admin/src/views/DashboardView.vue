<script setup lang="ts">
import { computed } from "vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Card } from "@/components/ui/card";
import ListEmpty from "@/components/list/ListEmpty.vue";
import { Skeleton } from "@/components/ui/skeleton";
import CatalogTiles from "@/dashboard/CatalogTiles.vue";
import FreshnessBar from "@/dashboard/FreshnessBar.vue";
import RecentOrders from "@/dashboard/RecentOrders.vue";
import SalesTiles from "@/dashboard/SalesTiles.vue";
import TodoCard from "@/dashboard/TodoCard.vue";
import { todoFor } from "@/dashboard/todo";
import { useDashboard } from "@/dashboard/useDashboard";
import { useRecentOrders } from "@/dashboard/useRecentOrders";
import { setPageTitle } from "@/layout/pageTitle";
import { useAccessDenied, useNotFound } from "@/layout/useAccessDenied";
import { can } from "@/auth/permissions";
import { useAuthStore } from "@/stores/auth";

// The dashboard has its own H1 instead of PageHeader, so it names the tab itself.
setPageTitle("Pulpit");
const accessDenied = useAccessDenied();
const notFound = useNotFound();

// The roles come from /me, which the layout loads; the card and the rows only hide what the API would refuse anyway.
const auth = useAuthStore();
const ordersAllowed = computed(() => can(auth.staff, "orders.view"));

const orders = useRecentOrders(ordersAllowed);
const { data, error, loading, updatedAt, refresh } = useDashboard(30000, () => void orders.reload());
const rows = computed(() => todoFor(auth.staff, data.value?.queues ?? null));
// Every staff member has the dashboard; one whose permissions cover none of its parts sees that, not an empty page.
const nothingToShow = computed(
  () => data.value !== null && !data.value.catalog && !data.value.sales && rows.value.length === 0 && !ordersAllowed.value,
);
</script>

<template>
  <div class="flex flex-col gap-3">
    <Alert
      v-if="accessDenied"
      data-testid="access-denied"
      variant="destructive"
    >
      <AlertDescription>Nie masz dostępu do tej strony.</AlertDescription>
    </Alert>
    <Alert
      v-else-if="notFound"
      data-testid="not-found"
      variant="destructive"
    >
      <AlertDescription>Nie ma takiej strony.</AlertDescription>
    </Alert>

    <h1 class="rounded-lg bg-page-title px-3 py-2 text-base font-bold text-heading">
      Pulpit
    </h1>
    <FreshnessBar
      :updated-at="updatedAt"
      :loading="loading"
      :error="error"
      @refresh="refresh()"
    />

    <CatalogTiles
      v-if="data?.catalog"
      :catalog="data.catalog"
      :queues="data.queues"
    />
    <div
      v-else-if="!data && loading"
      data-testid="dashboard-loading"
      class="grid grid-cols-1 gap-3 xl:grid-cols-3"
    >
      <Skeleton class="h-40" />
      <Skeleton class="h-40" />
      <Skeleton class="h-40" />
    </div>

    <SalesTiles
      v-if="data?.sales"
      :sales="data.sales"
    />

    <div class="grid grid-cols-1 gap-3 xl:grid-cols-3">
      <TodoCard
        v-if="rows.length > 0"
        :items="rows"
      />
      <RecentOrders
        v-if="ordersAllowed"
        :class="rows.length > 0 ? 'xl:col-span-2' : 'xl:col-span-3'"
        :items="orders.items.value"
        :loaded="orders.loaded.value"
        :error="orders.error.value"
        :forbidden="orders.forbidden.value"
        :retry="orders.reload"
      />
    </div>

    <Card
      v-if="nothingToShow"
      data-testid="dashboard-empty"
      class="gap-0 py-0"
    >
      <ListEmpty
        :filtered="false"
        empty-text="Na pulpicie nie ma części dostępnych dla Twoich uprawnień."
      />
    </Card>
  </div>
</template>
