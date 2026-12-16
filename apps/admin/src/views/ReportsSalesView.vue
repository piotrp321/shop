<script setup lang="ts">
import { computed, ref, useId, watch } from "vue";
import { useRoute, useRouter } from "vue-router";
import CardHeader from "@/components/CardHeader.vue";
import PageHeader from "@/components/PageHeader.vue";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { SelectItem } from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import { canExport } from "@/csv/csvExport";
import ReportToggle from "@/reports/ReportToggle.vue";
import SalesChart from "@/reports/SalesChart.vue";
import SalesMetrics from "@/reports/SalesMetrics.vue";
import SalesRankingCard from "@/reports/SalesRankingCard.vue";
import { CHART_METRICS, type ChartMetric, formatDayRange } from "@/reports/format";
import { isDay, PRESET_LABELS, queryOfRange, RANGE_PRESETS, type RangeChoice, type RangePreset, rangeFromQuery, warsawToday } from "@/reports/salesRange";
import { useSalesReport } from "@/reports/useSalesReport";
import { useAuthStore } from "@/stores/auth";

/**
 * „Raporty → Sprzedaż” (docs/features/sales-reports/spec.md, „Panel”): the range of days in the address, the metrics with
 * their change against the period before, the chart and the TOP 10 of products and categories. Everything shown comes
 * from the API; the panel only names the days of a chosen range.
 */
const route = useRoute();
const router = useRouter();
const auth = useAuthStore();

// The day the screen was opened on: the ranges that end „today” stay the same while the staff member looks at them.
const today = warsawToday();
const choice = computed<RangeChoice>(() => rangeFromQuery(route.query, today));
const range = computed(() => ({ from: choice.value.from, to: choice.value.to }));
const { report, loading, error, reload } = useSalesReport(range);

const preset = ref<RangePreset>(choice.value.preset);
const customFrom = ref(choice.value.from);
const customTo = ref(choice.value.to);
const customError = ref<string | null>(null);
watch(choice, (next) => {
  preset.value = next.preset;
  customFrom.value = next.from;
  customTo.value = next.to;
  customError.value = null;
});

const ids = { from: useId(), to: useId(), error: useId() };

function selectPreset(value: string): void {
  const next = value as RangePreset;
  preset.value = next;
  if (next === "custom") {
    customFrom.value = choice.value.from;
    customTo.value = choice.value.to;
    return;
  }
  void router.replace({ query: queryOfRange({ preset: next, from: "", to: "" }) });
}

function applyCustom(): void {
  if (!isDay(customFrom.value) || !isDay(customTo.value)) {
    customError.value = "Podaj obie daty.";
    return;
  }
  if (customFrom.value > customTo.value) {
    customError.value = "Data „Od” nie może być późniejsza niż „Do”.";
    return;
  }
  customError.value = null;
  void router.replace({ query: queryOfRange({ preset: "custom", from: customFrom.value, to: customTo.value }) });
}

const metric = ref<ChartMetric>("gross");
const exportAllowed = computed(() => canExport(auth.staff, "sales_report"));
const quiet = computed(() => report.value !== null && report.value.series.every((point) => (point.current?.[metric.value] ?? 0) === 0 && (point.previous?.[metric.value] ?? 0) === 0));
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      title="Sprzedaż"
      :crumbs="[{ label: 'Raporty' }, { label: 'Sprzedaż' }]"
    />

    <Card class="gap-0 p-5">
      <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
        <div class="flex flex-col gap-3 md:flex-row md:flex-wrap md:items-start">
          <ListSelect
            label="Zakres dat"
            prefix="Zakres"
            :model-value="preset"
            :value-text="PRESET_LABELS[preset]"
            testid="range-preset"
            class="md:w-64"
            @update:model-value="selectPreset"
          >
            <SelectItem
              v-for="option in RANGE_PRESETS"
              :key="option"
              :value="option"
            >
              {{ PRESET_LABELS[option] }}
            </SelectItem>
          </ListSelect>
          <form
            v-if="preset === 'custom'"
            data-testid="custom-range"
            class="flex flex-col gap-1.5"
            novalidate
            @submit.prevent="applyCustom"
          >
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <div class="flex items-center gap-2">
                <Label :for="ids.from">Od</Label>
                <Input
                  :id="ids.from"
                  v-model="customFrom"
                  type="date"
                  data-testid="custom-from"
                  class="w-40"
                  :aria-invalid="customError === null ? undefined : 'true'"
                  :aria-describedby="customError === null ? undefined : ids.error"
                />
              </div>
              <div class="flex items-center gap-2">
                <Label :for="ids.to">Do</Label>
                <Input
                  :id="ids.to"
                  v-model="customTo"
                  type="date"
                  data-testid="custom-to"
                  class="w-40"
                  :aria-invalid="customError === null ? undefined : 'true'"
                  :aria-describedby="customError === null ? undefined : ids.error"
                />
              </div>
              <Button
                type="submit"
                data-testid="custom-apply"
              >
                Pokaż
              </Button>
            </div>
            <p
              v-if="customError !== null"
              :id="ids.error"
              role="alert"
              data-testid="custom-error"
              class="text-xs text-status-danger"
            >
              {{ customError }}
            </p>
          </form>
        </div>
        <CsvExportButton
          v-if="exportAllowed"
          type="sales_report"
          :filters="() => ({ from: choice.from, to: choice.to })"
        />
      </div>
      <p
        role="status"
        data-testid="report-status"
        class="mt-3 text-sm text-muted-foreground"
      >
        <template v-if="loading">
          Wczytuję raport…
        </template>
        <template v-else-if="report">
          {{ formatDayRange(report.from, report.to) }} wobec {{ formatDayRange(report.previousFrom, report.previousTo) }}
        </template>
      </p>
    </Card>

    <Alert
      v-if="error"
      data-testid="report-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center justify-between gap-3">
        <span>{{ error }}</span>
        <Button
          type="button"
          variant="outline"
          size="sm"
          data-testid="report-retry"
          @click="reload()"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>

    <div
      v-if="!report && loading"
      data-testid="report-loading"
      class="flex flex-col gap-3"
    >
      <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
        <Skeleton
          v-for="index in 9"
          :key="index"
          class="h-40"
        />
      </div>
      <Skeleton class="h-96" />
    </div>

    <div
      v-if="report"
      class="flex flex-col gap-3"
      :aria-busy="loading ? 'true' : undefined"
    >
      <SalesMetrics :report="report" />

      <Card
        class="gap-0 py-0"
        data-testid="chart-card"
      >
        <CardHeader title="Sprzedaż w czasie">
          <template #actions>
            <ReportToggle
              v-model="metric"
              label="Metryka wykresu"
              :options="CHART_METRICS"
              testid="chart-metric"
            />
          </template>
        </CardHeader>
        <div class="p-5">
          <p
            v-if="quiet"
            data-testid="chart-empty"
            class="mb-3 text-sm text-muted-foreground"
          >
            Brak sprzedaży w wybranym i poprzednim okresie.
          </p>
          <SalesChart
            :report="report"
            :metric="metric"
          />
        </div>
      </Card>

      <div class="grid grid-cols-1 gap-3 xl:grid-cols-2">
        <SalesRankingCard
          title="TOP 10 produktów"
          kind="product"
          :by-gross="report.ranking.productsByGross"
          :by-quantity="report.ranking.productsByQuantity"
          :currency="report.currency"
        />
        <SalesRankingCard
          title="TOP 10 kategorii"
          kind="category"
          :by-gross="report.ranking.categoriesByGross"
          :by-quantity="report.ranking.categoriesByQuantity"
          :currency="report.currency"
        />
      </div>
    </div>
  </div>
</template>
