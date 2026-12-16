<script setup lang="ts">
import { Check, ChevronLeft, ChevronRight, Plus, Search } from "lucide-vue-next";
import { computed, nextTick, ref, useId } from "vue";
import DegradedNotice from "@/components/list/DegradedNotice.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { useCursorPager } from "@/composables/useCursorPager";
import { MAX_NAME_SEARCH_LENGTH, useNameSearch } from "@/composables/useNameSearch";
import { usePagerFocus } from "@/composables/usePagerFocus";
import { fetchStockPage, type StockQuery, type StockRow, stockRows } from "@/inventory/stockPage";
import { focusAfterAction } from "@/lib/focus";
import { variantName } from "@/lib/variantName";

/**
 * Chooses the variants of a stock transfer from the stock list (`GET /api/v1/admin/stock`, docs/features/stock-transfers/spec.md,
 * A6): the API finds a product by its name or by the exact SKU of a variant. A row per variant with a button that adds it
 * (`add`); a variant already in the transfer is marked „Dodano”. Built like `PromotionVariantPicker`: 25 products per page,
 * the query only in memory (the address belongs to the form), the focus back in the search after an add, the controls off
 * one by one while the form is locked.
 */
const props = defineProps<{ chosen: string[]; locked?: boolean }>();
const emit = defineEmits<{ add: [row: StockRow]; close: [] }>();

const PICKER_PAGE_SIZE = 25;

const query = ref<StockQuery>({ q: null, category: null, perPage: PICKER_PAGE_SIZE });
const name = useNameSearch({ apply: (term) => (query.value = { ...query.value, q: term }) });
const pager = useCursorPager(fetchStockPage, query);

const search = name.search;
const searchHint = name.hint;
const rows = computed(() => stockRows(pager.items.value));
const { loading, loaded, error, degraded, hasPrevious, hasNext, pageNumber, goNext, goPrevious, retry } = pager;

const hintId = useId();
const searchField = ref<InstanceType<typeof Input> | null>(null);
const previousButton = ref<InstanceType<typeof Button> | null>(null);
const nextButton = ref<InstanceType<typeof Button> | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);
const region = ref<HTMLElement | null>(null);
const { press, onFocusOut } = usePagerFocus({ hasPrevious, hasNext, previous: previousButton, next: nextButton });

const HEAD = "px-2.5 text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase";

function goTo(which: "previous" | "next"): void {
  press(which);
  void (which === "next" ? goNext() : goPrevious());
}

async function retryAndRefocus(): Promise<void> {
  const trigger = (retryButton.value?.$el as HTMLElement | undefined) ?? null;
  await retry();
  await nextTick();
  focusAfterAction(trigger, region.value ?? ((searchField.value?.$el as HTMLElement | undefined) ?? null));
}

function focusSearch(): void {
  (searchField.value?.$el as HTMLElement | undefined)?.focus();
}
defineExpose({ focusSearch });

const isChosen = (row: StockRow) => props.chosen.includes(row.variantId);

// The button that had the focus is off once the variant is added: the focus goes back to the search.
function addVariant(row: StockRow): void {
  emit("add", row);
  focusSearch();
}
</script>

<template>
  <section
    data-testid="picker"
    class="flex flex-col gap-3 rounded-lg border border-separator p-4"
    aria-label="Wybór wariantów"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="flex w-full max-w-sm min-w-0 flex-col gap-1 sm:w-72">
        <div class="relative">
          <Search
            class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
            aria-hidden="true"
          />
          <Input
            ref="searchField"
            v-model="search"
            data-testid="picker-search"
            type="search"
            class="pl-9"
            :maxlength="MAX_NAME_SEARCH_LENGTH"
            placeholder="Nazwa produktu albo SKU"
            aria-label="Szukaj po nazwie produktu albo SKU"
            :aria-describedby="hintId"
            :disabled="locked"
          />
        </div>
        <p
          :id="hintId"
          role="status"
          data-testid="picker-hint"
          class="text-xs text-muted-foreground empty:hidden"
        >
          {{ searchHint }}
        </p>
      </div>
      <Button
        type="button"
        variant="outline"
        data-testid="close-picker"
        :disabled="locked"
        @click="emit('close')"
      >
        Zamknij wybór
      </Button>
    </div>

    <DegradedNotice :degraded="degraded" />

    <Alert
      v-if="error"
      data-testid="picker-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          ref="retryButton"
          type="button"
          variant="outline"
          size="sm"
          data-testid="picker-retry"
          :disabled="locked"
          @click="retryAndRefocus()"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>

    <template v-if="loaded">
      <p
        v-if="rows.length === 0"
        data-testid="picker-empty"
        class="py-4 text-center text-sm text-muted-foreground"
      >
        Brak produktów spełniających kryteria.
      </p>
      <div
        v-else
        ref="region"
        role="region"
        aria-label="Warianty do wyboru"
        tabindex="0"
        :aria-busy="loading"
        class="max-h-[max(12rem,min(60dvh,100dvh-22rem))] overflow-auto"
      >
        <table class="w-full caption-bottom text-sm">
          <TableHeader>
            <TableRow class="bg-muted hover:bg-muted">
              <TableHead
                scope="col"
                :class="HEAD"
              >
                Produkt
              </TableHead>
              <TableHead
                scope="col"
                :class="HEAD"
              >
                Wariant
              </TableHead>
              <TableHead
                scope="col"
                :class="HEAD"
              >
                SKU
              </TableHead>
              <TableHead
                scope="col"
                :class="HEAD"
              >
                Dodaj
              </TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            <TableRow
              v-for="row in rows"
              :key="row.variantId"
              data-testid="picker-row"
            >
              <TableCell class="px-2.5 py-3 whitespace-normal">
                <span
                  v-if="row.first"
                  class="font-bold break-words text-heading"
                >{{ row.name }}</span>
              </TableCell>
              <TableCell class="px-2.5 py-3 whitespace-normal">
                {{ row.label === "" ? "Wariant domyślny" : row.label }}
              </TableCell>
              <TableCell
                data-testid="picker-sku"
                class="px-2.5 py-3 break-all"
              >
                {{ row.sku === "" ? "—" : row.sku }}
              </TableCell>
              <TableCell class="px-2.5 py-3">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  data-testid="add-variant"
                  :aria-label="`${isChosen(row) ? 'Dodano' : 'Dodaj'}: ${variantName(row)}`"
                  :disabled="locked || isChosen(row)"
                  @click="addVariant(row)"
                >
                  <Check
                    v-if="isChosen(row)"
                    aria-hidden="true"
                  />
                  <Plus
                    v-else
                    aria-hidden="true"
                  />
                  {{ isChosen(row) ? "Dodano" : "Dodaj" }}
                </Button>
              </TableCell>
            </TableRow>
          </TableBody>
        </table>
      </div>
    </template>
    <div
      v-else-if="loading && !error"
      class="flex flex-col gap-2"
    >
      <Skeleton
        v-for="index in 3"
        :key="index"
        class="h-12"
      />
    </div>

    <div
      v-if="loaded"
      class="flex flex-wrap items-center justify-end gap-3"
      @focusout="onFocusOut"
    >
      <Button
        ref="previousButton"
        type="button"
        variant="outline"
        size="sm"
        data-testid="picker-previous"
        :disabled="locked || !hasPrevious"
        @click="goTo('previous')"
      >
        <ChevronLeft aria-hidden="true" />
        Poprzednia
      </Button>
      <span class="min-w-20 text-center text-sm tabular-nums">Strona {{ pageNumber }}</span>
      <Button
        ref="nextButton"
        type="button"
        variant="outline"
        size="sm"
        data-testid="picker-next"
        :disabled="locked || !hasNext"
        @click="goTo('next')"
      >
        Następna
        <ChevronRight aria-hidden="true" />
      </Button>
    </div>
  </section>
</template>
