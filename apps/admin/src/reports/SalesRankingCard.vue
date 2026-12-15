<script setup lang="ts">
import { computed, ref } from "vue";
import { RouterLink } from "vue-router";
import { can } from "@/auth/permissions";
import CardHeader from "@/components/CardHeader.vue";
import { Card } from "@/components/ui/card";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { formatMoney } from "@/prices/format";
import type { components } from "@/api/schema";
import { useAuthStore } from "@/stores/auth";
import ReportToggle from "./ReportToggle.vue";
import { formatCount } from "./format";

type Item = components["schemas"]["SalesRankingItemResponse"];
type Order = "gross" | "quantity";

/**
 * A TOP 10 of the sales report (docs/features/sales-reports/spec.md, D4): the products or the categories as the API
 * ranked them, by the gross (first) or by the pieces. A product links to its form in the panel; one the catalog no
 * longer has is named so and links nowhere.
 */
const props = defineProps<{
  title: string;
  kind: "product" | "category";
  byGross: Item[];
  byQuantity: Item[];
  currency: string;
}>();

const order = ref<Order>("gross");
// A product is a link only for the staff who see the product screens; the report itself is reports.sales.view.
const auth = useAuthStore();
const seesProducts = computed(() => can(auth.staff, "catalog.products.view"));
const items = computed(() => (order.value === "gross" ? props.byGross : props.byQuantity));
const nameLabel = computed(() => (props.kind === "product" ? "Produkt" : "Kategoria"));
const missing = computed(() => (props.kind === "product" ? "Produkt usunięty z katalogu" : "Kategoria usunięta"));
const ORDERS: { value: Order; label: string }[] = [
  { value: "gross", label: "Brutto" },
  { value: "quantity", label: "Sztuki" },
];
</script>

<template>
  <Card
    class="gap-0 py-0"
    :data-testid="`ranking-${kind}`"
  >
    <CardHeader :title="title">
      <template #actions>
        <ReportToggle
          v-model="order"
          :label="`${title}: kolejność`"
          :options="ORDERS"
          :testid="`ranking-${kind}-order`"
        />
      </template>
    </CardHeader>
    <p
      v-if="items.length === 0"
      data-testid="ranking-empty"
      class="px-5 py-8 text-center text-sm text-muted-foreground"
    >
      Brak sprzedaży w wybranym okresie.
    </p>
    <Table v-else>
      <TableHeader>
        <TableRow>
          <TableHead class="w-10 text-right">
            #
          </TableHead>
          <TableHead>{{ nameLabel }}</TableHead>
          <TableHead class="text-right">
            Sztuki
          </TableHead>
          <TableHead class="text-right">
            Brutto
          </TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        <TableRow
          v-for="(item, index) in items"
          :key="item.id"
          data-testid="ranking-row"
        >
          <TableCell class="text-right text-muted-foreground tabular-nums">
            {{ index + 1 }}
          </TableCell>
          <TableCell class="min-w-32 font-medium break-words whitespace-normal text-heading">
            <RouterLink
              v-if="kind === 'product' && item.name !== null && seesProducts"
              :to="{ name: 'product', params: { id: item.id } }"
              class="rounded-sm hover:text-interface hover:underline"
            >
              {{ item.name }}
            </RouterLink>
            <span
              v-else
              :class="item.name === null ? 'text-muted-foreground italic' : ''"
            >{{ item.name ?? missing }}</span>
          </TableCell>
          <TableCell class="text-right tabular-nums">
            {{ formatCount(item.quantity) }}
          </TableCell>
          <TableCell class="text-right tabular-nums">
            {{ formatMoney(item.gross, currency) }}
          </TableCell>
        </TableRow>
      </TableBody>
    </Table>
  </Card>
</template>
