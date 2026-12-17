<script setup lang="ts">
import { ArrowUpDown, Search, SlidersHorizontal } from "lucide-vue-next";
import { computed, ref, useId } from "vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { SelectItem } from "@/components/ui/select";
import type { SortOption } from "@/composables/listSort";
import ListSelect from "./ListSelect.vue";

/**
 * The toolbar of a list (docs/features/admin-design/spec.md, „Standard listy”): the search (when the API has one, with a
 * hint under it for a text that is too short; `submit` is Enter in it, for a list that searches on Enter), the filters of the list (slot `filters`), „Wyczyść filtry” while a filter
 * or the search is set, the order of the list (`Select` „Sortuj”, when the list has `sortOptions`; an option that the filters
 * in use do not allow is disabled with its reason, which is also in a status text under the field), the number of rows per
 * page (10, 25 or 50) and the main action of the list on the right (slot `actions`). Below 640 px the filters, the order and
 * the page size are folded under „Filtry” (with the number of the filters set, `aria-expanded`); a filter set does not
 * fold them. The folding is CSS only (`max-sm:hidden`), so the controls stay in the DOM at every width.
 */
const props = withDefaults(
  defineProps<{
    /** The text of the search field; undefined for a list that cannot be searched. */
    search?: string;
    searchLabel?: string;
    searchPlaceholder?: string;
    searchMax?: number;
    searchHint?: string | null;
    /**
     * What the search takes, always in the accessible description of the field but not shown (the pattern has no permanent
     * hints under the search): a `searchHint` equal to it is not shown either, any other hint (a text too short) is.
     */
    searchRule?: string;
    /** The search runs on Enter only (not while typing): a visible „Enter wyszukuje.” under the field while no hint shows. */
    searchOnEnter?: boolean;
    /** The search is off (another filter excludes it): the field is disabled; `searchHint` or `searchDescribedBy` says why. */
    searchDisabled?: boolean;
    /** The id of another text that describes the field (a status elsewhere on the page, so it is not announced twice). */
    searchDescribedBy?: string;
    /** True while a filter or the search is set: „Wyczyść filtry” shows. */
    filtered: boolean;
    perPage: number;
    perPageOptions?: number[];
    /** The orders of the list; undefined for a list that cannot be sorted. */
    sortOptions?: readonly SortOption[];
    /** The key of the order in use; null when the list is in an order of its own (no option applies): `sortPlaceholder` shows. */
    sort?: string | null;
    sortPlaceholder?: string;
    /**
     * `paces` is the toolbar of the product screen of Paces: the search on the left and the actions (slot `actions`) on the
     * right of one row, under them „Filtruj:”, the filters, the order (a compact „Sortuj” like the filters: its name while
     * `sort` is null, the chosen order alone otherwise) and the page size, wrapping over the whole width (two columns
     * below 768 px).
     */
    variant?: "default" | "paces";
    /** How many filters are set, shown on „Filtry” below 640 px; undefined shows none. */
    filterCount?: number;
  }>(),
  {
    search: undefined,
    searchLabel: "Szukaj",
    searchPlaceholder: undefined,
    searchMax: undefined,
    searchHint: null,
    searchOnEnter: false,
    searchRule: undefined,
    searchDisabled: false,
    searchDescribedBy: undefined,
    perPageOptions: () => [10, 25, 50],
    sortOptions: undefined,
    sort: null,
    sortPlaceholder: undefined,
    variant: "default",
    filterCount: undefined,
  },
);

defineEmits<{ "update:search": [value: string]; "update:perPage": [value: number]; "update:sort": [value: string]; clear: []; submit: [] }>();

const ids = { hint: useId(), rule: useId(), sortHint: useId(), filters: useId(), order: useId() };
// Below 640 px the filters are folded until „Filtry” opens them; from 640 px the class does nothing.
const filtersOpen = ref(false);
const folded = computed(() => (filtersOpen.value ? "" : "max-sm:hidden"));
const folds = computed(() => props.variant === "paces" ? ids.filters : `${ids.filters} ${ids.order}`);
const shownHint = computed(() => (props.searchHint === props.searchRule ? null : props.searchHint));
const sortLabel = computed(() => props.sortOptions?.find((option) => option.value === props.sort)?.label ?? props.sortPlaceholder ?? "");
// What the disabled options say, once each: a visible text (the options themselves are dimmed as disabled).
const sortHint = computed(() => [...new Set(props.sortOptions?.map((option) => option.disabledReason).filter((reason) => reason !== undefined))].join(" "));
const searchDescription = computed(() =>
  [props.searchRule === undefined ? null : ids.rule, ids.hint, props.searchDescribedBy ?? null].filter((id) => id !== null).join(" "),
);
const searchField = ref<InstanceType<typeof Input> | null>(null);

defineExpose({
  focusSearch: () => (searchField.value?.$el as HTMLElement | undefined)?.focus(),
});
</script>

<template>
  <!-- One row from 1024 px; narrower it wraps, and below 768 px every control has a row of its own (the main action of the
       list first). `paces`: a grid of two columns, the search and the actions in the left one, the filters in the right one. -->
  <div :class="['flex flex-col gap-3 border-b border-dashed border-separator px-5 py-4', variant === 'paces' ? 'md:grid md:grid-cols-[auto_1fr] md:items-center md:gap-2.5' : 'md:flex-row md:flex-wrap md:items-start']">
    <div
      v-if="search !== undefined"
      :class="['flex w-full min-w-0 flex-col gap-1 md:shrink-0', variant === 'paces' ? 'md:col-start-1 md:row-start-1 md:w-72' : 'md:w-64']"
    >
      <div class="relative">
        <Search
          class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden="true"
        />
        <Input
          ref="searchField"
          :model-value="search"
          type="search"
          data-testid="search"
          :class="variant === 'paces' ? 'pl-10' : 'pl-9'"
          :maxlength="searchMax"
          :disabled="searchDisabled"
          :placeholder="searchPlaceholder"
          :aria-label="searchLabel"
          :aria-describedby="searchDescription"
          @update:model-value="$emit('update:search', String($event ?? ''))"
          @keydown.enter.prevent="$emit('submit')"
        />
      </div>
      <p
        :id="ids.hint"
        role="status"
        data-testid="search-hint"
        class="text-xs text-muted-foreground empty:hidden"
      >
        {{ shownHint }}
      </p>
      <!-- Visible only; the rule read by a screen reader already says it. -->
      <p
        v-if="searchOnEnter && !shownHint"
        aria-hidden="true"
        data-testid="search-on-enter"
        class="text-xs text-muted-foreground"
      >
        Enter wyszukuje.
      </p>
      <span
        v-if="searchRule !== undefined"
        :id="ids.rule"
        class="sr-only"
      >{{ searchRule }}</span>
    </div>
    <Button
      type="button"
      variant="outline"
      class="self-start sm:hidden"
      data-testid="filters-toggle"
      :aria-expanded="filtersOpen"
      :aria-controls="folds"
      @click="filtersOpen = !filtersOpen"
    >
      <SlidersHorizontal aria-hidden="true" />
      Filtry
      <Badge
        v-if="filterCount !== undefined && filterCount > 0"
        variant="secondary"
        data-testid="filters-count"
      >
        {{ filterCount }}
      </Badge>
    </Button>
    <div
      v-if="variant === 'paces'"
      :id="ids.filters"
      :class="['grid grid-cols-2 items-center gap-2.5 md:col-span-2 md:row-start-2 md:flex md:flex-wrap', folded]"
    >
      <span class="col-span-2 text-sm font-semibold text-heading md:col-auto">Filtruj:</span>
      <slot name="filters" />
      <ListSelect
        v-if="sortOptions !== undefined"
        label="Sortuj"
        :icon="ArrowUpDown"
        empty-value=""
        :model-value="sort ?? ''"
        :value-text="sortLabel"
        testid="sort"
        class="w-full md:w-44"
        @update:model-value="$emit('update:sort', $event)"
      >
        <SelectItem
          v-for="option in sortOptions"
          :key="option.value"
          :value="option.value"
          :disabled="option.disabledReason !== undefined"
          data-testid="sort-option"
        >
          {{ option.label }}
        </SelectItem>
      </ListSelect>
      <Button
        v-if="filtered"
        type="button"
        variant="outline"
        data-testid="clear-filters"
        @click="$emit('clear')"
      >
        Wyczyść filtry
      </Button>
      <ListSelect
        label="Wierszy na stronie"
        :model-value="String(perPage)"
        :value-text="String(perPage)"
        value-only
        testid="per-page"
        class="w-full md:w-20"
        @update:model-value="$emit('update:perPage', Number($event))"
      >
        <SelectItem
          v-for="option in perPageOptions"
          :key="option"
          :value="String(option)"
        >
          {{ option }}
        </SelectItem>
      </ListSelect>
    </div>
    <div
      v-else
      :id="ids.filters"
      :class="['contents', folded]"
    >
      <slot name="filters" />
      <Button
        v-if="filtered"
        type="button"
        variant="outline"
        data-testid="clear-filters"
        @click="$emit('clear')"
      >
        Wyczyść filtry
      </Button>
    </div>
    <div
      v-if="variant === 'paces' && $slots.actions"
      class="flex flex-wrap items-center gap-2.5 md:col-start-2 md:row-start-1 md:justify-end"
    >
      <slot name="actions" />
    </div>
    <div
      v-if="variant !== 'paces'"
      class="flex flex-col gap-3 md:ml-auto md:flex-row md:flex-wrap md:items-start"
    >
      <div
        :id="ids.order"
        :class="['contents', folded]"
      >
        <div
          v-if="sortOptions !== undefined"
          class="flex flex-col gap-1"
        >
          <ListSelect
            label="Sortuj"
            :model-value="sort ?? undefined"
            :value-text="sortLabel"
            testid="sort"
            :described-by="ids.sortHint"
            class="md:w-60"
            @update:model-value="$emit('update:sort', $event)"
          >
            <SelectItem
              v-for="option in sortOptions"
              :key="option.value"
              :value="option.value"
              :disabled="option.disabledReason !== undefined"
              data-testid="sort-option"
            >
              <span class="flex flex-col">
                <span>{{ option.label }}</span>
                <span
                  v-if="option.disabledReason !== undefined"
                  class="text-xs text-muted-foreground"
                >{{ option.disabledReason }}</span>
              </span>
            </SelectItem>
          </ListSelect>
          <p
            :id="ids.sortHint"
            role="status"
            data-testid="sort-hint"
            class="max-w-60 text-xs text-muted-foreground empty:hidden"
          >
            {{ sortHint }}
          </p>
        </div>
        <ListSelect
          label="Wierszy na stronie"
          prefix="Na stronie"
          :model-value="String(perPage)"
          :value-text="String(perPage)"
          testid="per-page"
          class="md:w-36"
          @update:model-value="$emit('update:perPage', Number($event))"
        >
          <SelectItem
            v-for="option in perPageOptions"
            :key="option"
            :value="String(option)"
          >
            {{ option }}
          </SelectItem>
        </ListSelect>
      </div>
      <div
        v-if="$slots.actions"
        class="flex flex-col gap-3 md:flex-row md:items-start"
      >
        <slot name="actions" />
      </div>
    </div>
  </div>
</template>
