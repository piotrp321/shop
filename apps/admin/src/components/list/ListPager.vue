<script setup lang="ts">
import { ChevronLeft, ChevronRight } from "lucide-vue-next";
import { computed, ref, toRef, watch } from "vue";
import { Button } from "@/components/ui/button";
import type { ListTotal } from "@/composables/useCursorPager";
import { usePagerFocus } from "@/composables/usePagerFocus";

/**
 * The footer of a list (docs/features/admin-design/spec.md, „Standard listy”): „Pokazano X–Y” in a status region and the
 * buttons „Poprzednia strona” and „Następna strona” with the number of the page. The total of the first page of the
 * list (the API counts at most up to its limit) gives „Pokazano 1–25 z 1 234”, or „z ponad 10 000” when the count stopped
 * at the limit; without it there is no „z N”. There are no numbers of further pages. The focus stays on the pressed button, and when that button is disabled by the
 * page that came (the last or the first one) it moves to the other one, never to the body. A page that came after a press
 * starts where it is read: when the top of the card of the list is above the window, the window scrolls to it (under the
 * sticky topbar), so the new page is not read from its end.
 */
const props = withDefaults(
  defineProps<{
    hasPrevious: boolean;
    hasNext: boolean;
    pageNumber: number;
    /** The numbers of the first and the last row of the page, from `useCursorPager`; null when there are no rows. */
    range: { from: number; to: number } | null;
    /** The total of the list from `useCursorPager`; null or omitted when it is not known. */
    total?: ListTotal | null;
    /** What the numbers count when it is not the rows of the list: „produkty” gives „Pokazano produkty 1–25”. */
    noun?: string;
  }>(),
  { noun: "", total: null },
);

// Every number of the footer (the range and the total) is always grouped (the Polish rule leaves four digits together),
// with a no-break space so that a number never splits.
const number = new Intl.NumberFormat("pl-PL", { useGrouping: "always" });

const totalText = computed(() => {
  if (props.total === null) {
    return "";
  }
  return props.total.capped ? ` z ponad ${number.format(props.total.value)}` : ` z ${number.format(props.total.value)}`;
});

const rangeText = computed(() =>
  props.range === null ? "" : `Pokazano ${props.noun ? `${props.noun} ` : ""}${number.format(props.range.from)}–${number.format(props.range.to)}${totalText.value}`,
);

const emit = defineEmits<{ previous: []; next: [] }>();

const previousButton = ref<InstanceType<typeof Button> | null>(null);
const nextButton = ref<InstanceType<typeof Button> | null>(null);
const { press: remember, onFocusOut } = usePagerFocus({
  hasPrevious: toRef(props, "hasPrevious"),
  hasNext: toRef(props, "hasNext"),
  previous: previousButton,
  next: nextButton,
});

// The height of the sticky topbar (65 px) and the gap of the content above a card.
const TOP_OFFSET = 77;
const root = ref<HTMLElement | null>(null);
let pressed = false;

watch(
  () => props.pageNumber,
  () => {
    if (!pressed) {
      return;
    }
    pressed = false;
    const card = root.value?.closest<HTMLElement>("[data-slot=card]");
    const top = card?.getBoundingClientRect().top;
    if (top !== undefined && top < TOP_OFFSET) {
      window.scrollTo({ top: window.scrollY + top - TOP_OFFSET });
    }
  },
  { flush: "post" },
);

function press(which: "previous" | "next") {
  pressed = true;
  remember(which);
  if (which === "next") {
    emit("next");
  } else {
    emit("previous");
  }
}
</script>

<template>
  <div
    ref="root"
    class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2"
  >
    <p
      role="status"
      data-testid="range"
      class="text-sm text-muted-foreground"
    >
      {{ rangeText }}
    </p>
    <nav
      aria-label="Stronicowanie"
      class="flex items-center gap-1.5"
      @focusout="onFocusOut"
    >
      <Button
        ref="previousButton"
        type="button"
        variant="outline"
        size="icon-sm"
        data-testid="previous-page"
        aria-label="Poprzednia strona"
        :disabled="!hasPrevious"
        @click="press('previous')"
      >
        <ChevronLeft aria-hidden="true" />
      </Button>
      <!-- The current page in a filled square, as the pager of the pattern; „Strona” is read, not shown. -->
      <span
        data-testid="page-number"
        class="flex h-7.5 min-w-7.5 items-center justify-center rounded-md bg-interface px-2 text-sm text-interface-foreground tabular-nums"
      ><span class="sr-only">Strona </span>{{ pageNumber }}</span>
      <Button
        ref="nextButton"
        type="button"
        variant="outline"
        size="icon-sm"
        data-testid="next-page"
        aria-label="Następna strona"
        :disabled="!hasNext"
        @click="press('next')"
      >
        <ChevronRight aria-hidden="true" />
      </Button>
    </nav>
  </div>
</template>
