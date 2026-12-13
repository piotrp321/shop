<script setup lang="ts">
import { Check, Circle, Star } from "lucide-vue-next";
import { useId } from "vue";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { basedOnText, formatAverage, starsLabel } from "./format";
import type { ReviewSummary } from "./useReviewSummary";

/**
 * The strip of the ratings of the shop over the list of reviews, as the summary of the Paces reviews screen: the
 * illustration, the average with a star, how many published reviews it comes from and the distribution of the ratings
 * 5 to 1 (bars with the counts). From 1024 px the summary and the distribution are two columns parted by a dashed line.
 * While it loads it shows a skeleton; its error has a retry of its own and never stops the list under it.
 */
defineProps<{
  summary: ReviewSummary | null;
  loading: boolean;
  error: string | null;
}>();
defineEmits<{ retry: [] }>();

const headingId = useId();
const ILLUSTRATION_STARS = [1, 2, 3, 4, 5];
</script>

<template>
  <section
    :aria-labelledby="headingId"
    data-testid="review-summary"
    class="border-b border-dashed border-separator"
  >
    <h2
      :id="headingId"
      class="sr-only"
    >
      Podsumowanie ocen
    </h2>
    <div
      v-if="error"
      role="alert"
      data-testid="review-summary-error"
      class="m-5 flex flex-wrap items-center gap-3 rounded-lg border border-destructive px-4 py-3 text-sm text-destructive"
    >
      <span>{{ error }}</span>
      <Button
        type="button"
        variant="outline"
        size="sm"
        data-testid="review-summary-retry"
        @click="$emit('retry')"
      >
        Spróbuj ponownie
      </Button>
    </div>
    <div
      v-else-if="summary"
      class="lg:grid lg:grid-cols-2"
    >
      <div class="flex items-center gap-7.5 p-5 lg:border-r lg:border-dashed lg:border-separator">
        <div
          class="flex shrink-0 flex-col items-center gap-1.5"
          aria-hidden="true"
        >
          <span class="relative flex size-16 items-center justify-center">
            <Circle
              class="size-14 text-rating-muted"
              :stroke-width="2.5"
            />
            <Check
              class="absolute -top-0.5 left-3.5 size-12 text-rating"
              :stroke-width="3.5"
            />
          </span>
          <span class="flex gap-0.5 text-rating-muted">
            <Star
              v-for="star in ILLUSTRATION_STARS"
              :key="star"
              class="size-4 fill-current"
            />
          </span>
        </div>
        <div class="flex min-w-0 flex-col">
          <p
            data-testid="review-summary-average"
            class="flex items-center gap-2.5 text-xl font-bold text-foreground"
          >
            <template v-if="summary.average !== null">
              <span><span class="sr-only">Średnia ocena: </span>{{ formatAverage(summary.average) }}</span>
              <Star
                class="size-5 fill-current text-rating"
                aria-hidden="true"
              />
            </template>
            <template v-else>
              Brak ocen
            </template>
          </p>
          <p
            data-testid="review-summary-count"
            class="mt-2.5 text-sm"
          >
            {{ basedOnText(summary.count) }}
          </p>
          <p class="mt-2.5 text-xs leading-5 text-muted-foreground">
            Oceny klientów, którzy otrzymali kupiony produkt.
          </p>
        </div>
      </div>
      <ul
        aria-label="Rozkład ocen"
        class="flex flex-col justify-center gap-2.5 px-5 pb-5 lg:pt-5"
      >
        <li
          v-for="row in summary.stars"
          :key="row.rating"
          data-testid="review-summary-row"
          class="flex items-center gap-2.5"
        >
          <span class="min-w-20 text-sm">{{ starsLabel(row.rating) }}<span class="sr-only">:</span></span>
          <span
            class="flex h-2 flex-1 overflow-hidden rounded-full bg-search"
            aria-hidden="true"
          >
            <span
              class="rounded-full bg-primary"
              :style="{ width: `${row.percent}%` }"
            />
          </span>
          <span class="inline-flex min-w-7 justify-center rounded-full bg-status-neutral-soft px-1.5 py-0.5 text-2xs font-medium text-heading">
            {{ row.count }}<span class="sr-only">&nbsp;({{ row.percent }}%)</span>
          </span>
        </li>
      </ul>
    </div>
    <div
      v-else-if="loading"
      data-testid="review-summary-loading"
      class="p-5"
    >
      <Skeleton class="h-28" />
    </div>
  </section>
</template>
