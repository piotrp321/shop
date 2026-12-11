<script setup lang="ts">
import { computed, ref, useId, watch } from "vue";
import type { SalesReport } from "./useSalesReport";
import { bucketLabel, bucketTick, type ChartMetric, CHART_METRICS, formatAxis, formatDayRange, formatMetric } from "./format";

/**
 * The line chart of the sales report (docs/features/sales-reports/spec.md, D5): the current period as a solid line, the
 * period before as a dashed one, bucket by bucket as the API sent them. Pointing at the chart or moving along it with the
 * arrow keys shows both values of a bucket; the same values are in a table for screen readers. The scale of the axis is
 * only drawing: every value comes from the API.
 */
const props = defineProps<{ report: SalesReport; metric: ChartMetric }>();

const WIDTH = 1000;
const HEIGHT = 300;
const TICKS = 4;
const MAX_LABELS = 6;

const tableId = useId();
const plot = ref<HTMLElement | null>(null);
const active = ref<number | null>(null);

const series = computed(() => props.report.series);
const metricLabel = computed(() => CHART_METRICS.find((item) => item.value === props.metric)?.label ?? "");
const currentRange = computed(() => formatDayRange(props.report.from, props.report.to));
const previousRange = computed(() => formatDayRange(props.report.previousFrom, props.report.previousTo));

/** A round top of the axis at or above the highest value, so that the lines of the grid fall on round values. */
const top = computed(() => {
  const highest = Math.max(0, ...series.value.flatMap((point) => [point.current?.[props.metric] ?? 0, point.previous?.[props.metric] ?? 0]));
  if (highest === 0) {
    return TICKS;
  }
  const rough = highest / TICKS;
  const magnitude = 10 ** Math.floor(Math.log10(rough));
  const step = [1, 2, 2.5, 5, 10].map((factor) => factor * magnitude).find((candidate) => candidate >= rough) ?? 10 * magnitude;
  return Math.ceil(step) * TICKS;
});

const gridValues = computed(() => Array.from({ length: TICKS + 1 }, (_, index) => (top.value / TICKS) * (TICKS - index)));

function x(index: number): number {
  const count = series.value.length;
  return count <= 1 ? WIDTH / 2 : (index / (count - 1)) * WIDTH;
}

function y(value: number): number {
  return HEIGHT - (value / top.value) * HEIGHT;
}

/** The path of a line; a bucket without a value breaks it. */
function path(values: (number | null)[]): string {
  let drawn = "";
  let pen = false;
  values.forEach((value, index) => {
    if (value === null) {
      pen = false;
      return;
    }
    drawn += `${pen ? "L" : "M"}${x(index).toFixed(1)},${y(value).toFixed(1)}`;
    pen = true;
  });
  return drawn;
}

const currentPath = computed(() => path(series.value.map((point) => point.current?.[props.metric] ?? null)));
const previousPath = computed(() => path(series.value.map((point) => point.previous?.[props.metric] ?? null)));

const labels = computed(() => {
  const count = series.value.length;
  // Only the buckets of the current period are labelled; those only the longer period before has come last.
  const labelled = series.value.filter((point) => point.start !== null).length;
  const shown = Math.min(labelled, MAX_LABELS);
  const indexes = shown <= 1 ? [0] : Array.from({ length: shown }, (_, index) => Math.round((index * (labelled - 1)) / (shown - 1)));
  // A narrow screen has room for the first, the middle and the last label only.
  const narrow = new Set([indexes[0], indexes[Math.floor((indexes.length - 1) / 2)], indexes[indexes.length - 1]]);
  return [...new Set(indexes)].map((index) => ({
    index,
    left: count <= 1 ? 50 : (index / (count - 1)) * 100,
    text: bucketTick(series.value[index]?.start ?? "", props.report.granularity),
    wide: !narrow.has(index),
  }));
});

const point = computed(() => (active.value === null ? null : (series.value[active.value] ?? null)));
const pointLeft = computed(() => (active.value === null ? 0 : (x(active.value) / WIDTH) * 100));

function value(amount: number | null | undefined): string {
  return amount === null || amount === undefined ? "—" : formatMetric(props.metric, amount, props.report.currency);
}

function pick(event: PointerEvent): void {
  const box = plot.value?.getBoundingClientRect();
  const count = series.value.length;
  if (!box || box.width === 0 || count === 0) {
    return;
  }
  const share = Math.min(Math.max((event.clientX - box.left) / box.width, 0), 1);
  active.value = Math.round(share * (count - 1));
}

function step(event: KeyboardEvent): void {
  const last = series.value.length - 1;
  const at = active.value ?? 0;
  const next = { ArrowLeft: at - 1, ArrowRight: at + 1, Home: 0, End: last }[event.key];
  if (next === undefined || last < 0) {
    return;
  }
  event.preventDefault();
  active.value = Math.min(Math.max(next, 0), last);
}

watch(series, () => {
  active.value = null;
});
</script>

<template>
  <div class="flex flex-col gap-3">
    <ul
      class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-muted-foreground"
      data-testid="chart-legend"
    >
      <li class="flex items-center gap-2">
        <span
          class="w-5 border-t-2 border-interface"
          aria-hidden="true"
        />
        Bieżący okres: {{ currentRange }}
      </li>
      <li class="flex items-center gap-2">
        <span
          class="w-5 border-t-2 border-dashed border-muted-foreground"
          aria-hidden="true"
        />
        Poprzedni okres: {{ previousRange }}
      </li>
    </ul>

    <div class="grid grid-cols-[auto_1fr] gap-x-2">
      <div
        class="relative h-72 w-16"
        aria-hidden="true"
      >
        <span
          v-for="(grid, index) in gridValues"
          :key="index"
          class="absolute right-0 -translate-y-1/2 text-xs text-muted-foreground tabular-nums"
          :style="{ top: `${(index / TICKS) * 100}%` }"
        >{{ formatAxis(metric, grid, report.currency) }}</span>
      </div>
      <div
        ref="plot"
        data-testid="sales-chart"
        tabindex="0"
        role="group"
        :aria-label="`Wykres: ${metricLabel}, bieżący okres wobec poprzedniego. Strzałki w lewo i w prawo pokazują wartości kolejnych punktów.`"
        class="relative h-72 touch-none rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        @pointermove="pick"
        @pointerdown="pick"
        @pointerleave="active = null"
        @focus="active = active ?? series.length - 1"
        @blur="active = null"
        @keydown="step"
      >
        <svg
          :viewBox="`0 0 ${WIDTH} ${HEIGHT}`"
          preserveAspectRatio="none"
          class="absolute inset-0 size-full overflow-visible"
          aria-hidden="true"
        >
          <line
            v-for="(grid, index) in gridValues"
            :key="index"
            x1="0"
            :x2="WIDTH"
            :y1="y(grid)"
            :y2="y(grid)"
            class="stroke-separator"
            stroke-dasharray="4 4"
            vector-effect="non-scaling-stroke"
          />
          <path
            data-testid="chart-previous"
            :d="previousPath"
            fill="none"
            class="stroke-muted-foreground"
            stroke-width="2"
            stroke-dasharray="6 5"
            stroke-linejoin="round"
            vector-effect="non-scaling-stroke"
          />
          <path
            data-testid="chart-current"
            :d="currentPath"
            fill="none"
            class="stroke-interface"
            stroke-width="2.5"
            stroke-linejoin="round"
            vector-effect="non-scaling-stroke"
          />
        </svg>
        <template v-if="point && active !== null">
          <span
            class="pointer-events-none absolute inset-y-0 w-px bg-separator"
            :style="{ left: `${pointLeft}%` }"
            aria-hidden="true"
          />
          <span
            v-if="point.current"
            class="pointer-events-none absolute size-2.5 -translate-1/2 rounded-full border-2 border-card bg-interface"
            :style="{ left: `${pointLeft}%`, top: `${(y(point.current[metric]) / HEIGHT) * 100}%` }"
            aria-hidden="true"
          />
          <div
            data-testid="chart-tooltip"
            aria-hidden="true"
            class="pointer-events-none absolute top-2 z-10 flex min-w-48 flex-col gap-1 rounded-md border border-border bg-popover px-3 py-2 text-xs text-popover-foreground shadow-md"
            :class="pointLeft > 50 ? '-translate-x-full -ml-3' : 'ml-3'"
            :style="{ left: `${pointLeft}%` }"
          >
            <p class="flex items-center justify-between gap-3">
              <span class="flex items-center gap-1.5"><span class="w-3 border-t-2 border-interface" />{{ point.start ? bucketLabel(point.start, report.granularity) : "—" }}</span>
              <span class="font-semibold text-heading tabular-nums">{{ value(point.current?.[metric]) }}</span>
            </p>
            <p class="flex items-center justify-between gap-3 text-muted-foreground">
              <span class="flex items-center gap-1.5"><span class="w-3 border-t-2 border-dashed border-muted-foreground" />{{ point.previousStart ? bucketLabel(point.previousStart, report.granularity) : "—" }}</span>
              <span class="font-semibold tabular-nums">{{ value(point.previous?.[metric]) }}</span>
            </p>
          </div>
        </template>
      </div>
      <div />
      <div
        class="relative mt-2 h-4"
        aria-hidden="true"
      >
        <span
          v-for="label in labels"
          :key="label.index"
          data-testid="chart-label"
          class="absolute text-xs whitespace-nowrap text-muted-foreground"
          :class="[label.left === 0 ? '' : label.left === 100 ? '-translate-x-full' : '-translate-x-1/2', label.wide ? 'hidden md:block' : '']"
          :style="{ left: `${label.left}%` }"
        >{{ label.text }}</span>
      </div>
    </div>

    <!-- sr-only on the table itself does not narrow it: a table is as wide as its cells. -->
    <div class="sr-only">
      <table
        :id="tableId"
        data-testid="chart-table"
      >
        <caption>{{ metricLabel }}: bieżący okres ({{ currentRange }}) i poprzedni ({{ previousRange }})</caption>
        <thead>
          <tr>
            <th scope="col">
              Bieżący okres
            </th>
            <th scope="col">
              {{ metricLabel }}
            </th>
            <th scope="col">
              Poprzedni okres
            </th>
            <th scope="col">
              {{ metricLabel }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="(row, index) in series"
            :key="index"
          >
            <th scope="row">
              {{ row.start ? bucketLabel(row.start, report.granularity) : "—" }}
            </th>
            <td>{{ value(row.current?.[metric]) }}</td>
            <td>{{ row.previousStart ? bucketLabel(row.previousStart, report.granularity) : "—" }}</td>
            <td>{{ value(row.previous?.[metric]) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
