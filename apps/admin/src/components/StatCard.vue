<script setup lang="ts">
import { type Component } from "vue";
import type { RouteLocationRaw } from "vue-router";
import { RouterLink } from "vue-router";
import { Card } from "@/components/ui/card";

export type StatTone = "blue" | "violet" | "green" | "teal" | "amber";

/**
 * A statistic card of the product screens (the card of Paces: title, an icon in a round pastel circle, the number, and a
 * footer line with a dot): there is no card without data, so a `null` value renders nothing (the role has no such count).
 * `hint` is the title of the value (what the number is), `caption` a short word after it („szacunek”); `footer` is a line with a label and a value, whose
 * label is a link when it has `to`.
 */
defineProps<{
  title: string;
  icon: Component;
  tone: StatTone;
  value: string | null;
  hint?: string;
  caption?: string;
  footer?: { label: string; value?: string; to?: RouteLocationRaw; testId?: string };
}>();

// Whole class names, so that Tailwind finds them.
const TONES: Record<StatTone, { circle: string; dot: string }> = {
  blue: { circle: "bg-kpi-blue-soft text-kpi-blue", dot: "text-kpi-blue" },
  violet: { circle: "bg-kpi-violet-soft text-kpi-violet", dot: "text-kpi-violet" },
  green: { circle: "bg-kpi-green-soft text-kpi-green", dot: "text-kpi-green" },
  teal: { circle: "bg-kpi-teal-soft text-kpi-teal", dot: "text-kpi-teal" },
  amber: { circle: "bg-kpi-amber-soft text-kpi-amber", dot: "text-kpi-amber" },
};
</script>

<template>
  <Card
    v-if="value !== null"
    data-testid="stat-card"
    class="gap-0 p-5"
  >
    <h2 class="mb-2 text-base font-semibold text-heading">
      {{ title }}
    </h2>
    <div class="my-4 flex items-center gap-2.5">
      <span
        data-testid="stat-icon"
        :class="['flex size-9 shrink-0 items-center justify-center rounded-full', TONES[tone].circle]"
        aria-hidden="true"
      >
        <component
          :is="icon"
          class="size-5"
        />
      </span>
      <span
        data-testid="stat-value"
        :title="hint"
        class="text-xl font-medium text-heading tabular-nums"
      >{{ value }}</span>
      <span
        v-if="caption"
        data-testid="stat-caption"
        class="text-sm text-muted-foreground"
      >{{ caption }}</span>
    </div>
    <div
      v-if="footer"
      :data-testid="footer.testId ?? 'stat-footer'"
      class="mt-auto flex items-center justify-between gap-2 text-sm"
    >
      <span class="flex items-center gap-1.5 text-muted-foreground">
        <span
          :class="['size-2 shrink-0 rounded-full bg-current', TONES[tone].dot]"
          aria-hidden="true"
        />
        <RouterLink
          v-if="footer.to"
          :to="footer.to"
          class="rounded-sm underline-offset-4 hover:text-interface hover:underline"
        >{{ footer.label }}</RouterLink>
        <span v-else>{{ footer.label }}</span>
      </span>
      <span
        v-if="footer.value !== undefined"
        class="font-semibold text-heading tabular-nums"
      >{{ footer.value }}</span>
    </div>
  </Card>
</template>
