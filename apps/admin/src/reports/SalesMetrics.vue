<script setup lang="ts">
import { computed } from "vue";
import { Banknote, Calculator, Package, ReceiptText, ShoppingCart, Undo2, Wallet } from "lucide-vue-next";
import type { Component } from "vue";
import KpiTile, { type KpiTone, type KpiTrend } from "@/dashboard/KpiTile.vue";
import { formatMoney } from "@/prices/format";
import type { SalesReport } from "./useSalesReport";
import { formatChange, formatCount } from "./format";

type Totals = SalesReport["current"];
type Metric = keyof Totals;

/**
 * The metrics of the sales report (docs/features/sales-reports/spec.md, D2) for the current period, each with its value
 * in the period before and the change the API computed. A rise of the refunds is shown as bad news.
 */
const props = defineProps<{ report: SalesReport }>();

const METRICS: { metric: Metric; title: string; icon: Component; tone: KpiTone; money: boolean; lowerIsBetter?: boolean }[] = [
  { metric: "gross", title: "Sprzedaż brutto", icon: Banknote, tone: "green", money: true },
  { metric: "net", title: "Sprzedaż netto", icon: ReceiptText, tone: "teal", money: true },
  { metric: "orderCount", title: "Opłacone zamówienia", icon: ShoppingCart, tone: "blue", money: false },
  { metric: "quantity", title: "Sprzedane sztuki", icon: Package, tone: "violet", money: false },
  { metric: "averageOrderGross", title: "Średnia wartość zamówienia brutto", icon: Calculator, tone: "blue", money: true },
  { metric: "refundGross", title: "Zwroty brutto", icon: Undo2, tone: "amber", money: true, lowerIsBetter: true },
  { metric: "refundNet", title: "Zwroty netto", icon: Undo2, tone: "amber", money: true, lowerIsBetter: true },
  { metric: "grossAfterRefunds", title: "Sprzedaż po zwrotach brutto", icon: Wallet, tone: "green", money: true },
  { metric: "netAfterRefunds", title: "Sprzedaż po zwrotach netto", icon: Wallet, tone: "teal", money: true },
];

function shown(value: number | null, money: boolean): string {
  if (value === null) {
    return "—";
  }
  return money ? formatMoney(value, props.report.currency) : formatCount(value);
}

function trend(change: number | null, lowerIsBetter: boolean): KpiTrend {
  if (change === null) {
    return { label: "brak danych do porównania", tone: "neutral" };
  }
  const good = lowerIsBetter ? change < 0 : change > 0;
  const tone = change === 0 ? "neutral" : good ? "success" : "danger";
  return { label: `${formatChange(change)} vs poprzedni okres`, tone };
}

const tiles = computed(() =>
  METRICS.map((item) => ({
    ...item,
    value: shown(props.report.current[item.metric], item.money),
    trend: trend(props.report.change[item.metric], item.lowerIsBetter ?? false),
    footer: { label: "Poprzedni okres", value: shown(props.report.previous[item.metric], item.money) },
  })),
);
</script>

<template>
  <section
    aria-label="Metryki sprzedaży"
    data-testid="sales-metrics"
    class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3"
  >
    <KpiTile
      v-for="tile in tiles"
      :key="tile.metric"
      :data-metric="tile.metric"
      :title="tile.title"
      :icon="tile.icon"
      :tone="tile.tone"
      :value="tile.value"
      :trend="tile.trend"
      :footer="tile.footer"
    />
  </section>
</template>
