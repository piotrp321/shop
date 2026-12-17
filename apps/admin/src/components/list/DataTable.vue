<script lang="ts">
export interface ListColumn<Row> {
  key: string;
  header: string;
  /**
   * The width below which the column is hidden: `2xl` is 1536 px, `xl` 1280 px, `lg` 1024 px, `md` 900 px. Its value then
   * shows as a line of the main cell, with the header as the label, so no information is lost on a narrow screen.
   */
  hideBelow?: "2xl" | "xl" | "lg" | "md";
  /** The text of the line in the main cell; required for a column that can be hidden. */
  text?: (row: Row) => string;
  align?: "right";
  /** The column of the main cell (the first one when none says so): it carries the lines of the hidden columns. */
  main?: boolean;
  /** The direction the list is sorted by this column in; the header says so with `aria-sort`. A column the list is not sorted by has none. */
  sort?: "ascending" | "descending";
  /** The header is a button that emits `sort` with the key of the column (the view says which order a press gives); an arrow shows the direction. */
  sortable?: boolean;
  /** The column stays at the right edge of the scrolling region (the actions of a wide list), with the background of its row. */
  sticky?: boolean;
}
</script>

<script setup lang="ts" generic="Row">
import { ArrowDown, ArrowUp, ArrowUpDown } from "lucide-vue-next";
import { computed, nextTick, ref, watch } from "vue";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { restoreListScroll } from "@/composables/listMemory";
import { cn } from "@/lib/utils";
import { focusAfterAction } from "@/lib/focus";
import ScrollEdgeShadows from "./ScrollEdgeShadows.vue";
import { useScrollEdges } from "./useScrollEdges";

/**
 * The table of a list on the `Table` of shadcn-vue (docs/features/admin-design/spec.md, „Standard listy”). The cells are
 * the slots `cell-<key>` (`row`), the empty list is the slot `empty`; the main cell may also have a `lead` (a thumbnail)
 * before its text, and under the text it shows the lines of the columns that are hidden. It also shows what the list is in: a skeleton of
 * rows for the first load, the table marked `aria-busy` for the later ones, and the error (`role="alert"`) with
 * „Spróbuj ponownie” (none for a 403). The error of a list that never loaded stands alone, without a table; the error
 * of a neighbouring page stands over the page that is shown. A retry ends with the focus where it can be: on
 * the button while it is still there, otherwise on the alert, the table or the empty state, never on the body (#337).
 *
 * `cards` shows the rows as a list of cards (`<ul>` named by `label`, a `<li>` per row with `rowTestid`, the content is the
 * slot `card`) instead of the table, for a narrow screen: the view picks one layout, never both. The states around it
 * (skeleton, error, empty) are the same.
 *
 * A column with `sortable` has a button for a header (`sort` event); the slot `error-actions` adds buttons to the error next to „Spróbuj ponownie”.
 *
 * A table wider than its card scrolls in its own region (`role="region"` named by the list, `tabindex="0"`), with a
 * shadow at the edge that has more behind it (WCAG 1.4.10); the page itself never scrolls sideways.
 *
 * Once the rows are shown, a list the staff member returned to scrolls back to where it was left (`restoreListScroll`).
 */
const props = withDefaults(
  defineProps<{
    /** The name of the scrolling region, e.g. „Lista produktów”. */
    label: string;
    columns: ListColumn<Row>[];
    rows: Row[];
    rowKey: (row: Row) => string;
    rowTestid?: string;
    /**
     * Groups the rows (a list of variants under their product): consecutive rows with the same key are one group, and a
     * row of the group comes before them, with the slot `group` (`row` is the first row of the group) in one header cell
     * (`<th scope="rowgroup">`) over the whole width. A group is a `<tbody>` of its own. The row of a group has no cells of the columns.
     */
    groupKey?: (row: Row) => string;
    groupTestid?: string;
    /** Shows the rows as cards (slot `card`) instead of a table. */
    cards?: boolean;
    /** Shows the rows as the tiles of a grid (1, 2 and from 1280 px 4 columns; slot `card`), with a grid of skeletons while loading. */
    tiles?: boolean;
    /**
     * Hides the columns by the width of the table's own box instead of the window (container queries): `lg` is then
     * 48 rem and `md` 36 rem of the box. For a table in a card of a narrower column (a form), where the window width says
     * nothing about the room.
     */
    containerWidth?: boolean;
    /** The `data-testid` of the error message; a list that keeps the identifier of its old view passes it. */
    errorTestid?: string;
    loading: boolean;
    loaded: boolean;
    error: string | null;
    forbidden: boolean;
    retry: () => Promise<void>;
  }>(),
  { rowTestid: "row", groupKey: undefined, groupTestid: "group-row", cards: false, tiles: false, containerWidth: false, errorTestid: "list-error" },
);

const emit = defineEmits<{ sort: [key: string] }>();

watch(
  () => props.loaded,
  (loaded) => {
    if (loaded) {
      restoreListScroll();
    }
  },
  { immediate: true },
);

interface Section {
  key: string;
  /** The first row of the group; null when the rows are not grouped. */
  head: Row | null;
  rows: Row[];
}

const sections = computed<Section[]>(() => {
  const groupKey = props.groupKey;
  if (groupKey === undefined) {
    return [{ key: "", head: null, rows: props.rows }];
  }
  const result: Section[] = [];
  for (const row of props.rows) {
    const key = groupKey(row);
    const last = result[result.length - 1];
    if (last !== undefined && last.key === key) {
      last.rows.push(row);
    } else {
      result.push({ key, head: row, rows: [row] });
    }
  }
  return result;
});

// The hide classes are written out in full so that Tailwind finds them.
type Below = NonNullable<ListColumn<Row>["hideBelow"]>;
const HIDDEN_CELL = { "2xl": "hidden 2xl:table-cell", xl: "hidden xl:table-cell", lg: "hidden lg:table-cell", md: "hidden min-[900px]:table-cell" } as const;
const HIDDEN_LINE = { "2xl": "2xl:hidden", xl: "xl:hidden", lg: "lg:hidden", md: "min-[900px]:hidden" } as const;
const HIDDEN_CELL_BOX = { "2xl": "hidden @6xl:table-cell", xl: "hidden @5xl:table-cell", lg: "hidden @3xl:table-cell", md: "hidden @xl:table-cell" } as const;
const HIDDEN_LINE_BOX = { "2xl": "@6xl:hidden", xl: "@5xl:hidden", lg: "@3xl:hidden", md: "@xl:hidden" } as const;
const hiddenCell = (below: Below) => (props.containerWidth ? HIDDEN_CELL_BOX : HIDDEN_CELL)[below];
const hiddenLine = (below: Below) => (props.containerWidth ? HIDDEN_LINE_BOX : HIDDEN_LINE)[below];

const mainKey = computed(() => (props.columns.find((column) => column.main) ?? props.columns[0])?.key);
const hiddenColumns = computed(() => props.columns.filter((column) => column.hideBelow !== undefined));

// A sticky cell covers what scrolls under it: the card under the (translucent) colour of the row.
const STICKY_CELL = "sticky right-0 z-1 bg-card group-hover/row:bg-linear-to-r group-hover/row:from-table-row-hover group-hover/row:to-table-row-hover";
const STICKY_HEAD = "sticky right-0 z-1 bg-card bg-linear-to-r from-table-head to-table-head";

const cellClass = (column: ListColumn<Row>) =>
  cn(
    "px-2.5 py-3 first:pl-4.5 last:pr-4.5",
    column.align === "right" && "text-right",
    column.hideBelow && hiddenCell(column.hideBelow),
    column.key === mainKey.value && "whitespace-normal",
    column.sticky && STICKY_CELL,
  );

const alertElement = ref<HTMLElement | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);
const region = ref<HTMLElement | null>(null);
const table = ref<HTMLElement | null>(null);
const emptyRegion = ref<HTMLElement | null>(null);
const cardList = ref<HTMLElement | null>(null);

async function retryAndRefocus() {
  const trigger = (retryButton.value?.$el as HTMLElement | undefined) ?? null;
  await props.retry();
  await nextTick();
  focusAfterAction(trigger, alertElement.value ?? region.value ?? cardList.value ?? emptyRegion.value);
}

const { edges, measure } = useScrollEdges(region, table);
</script>

<template>
  <div :class="cn('flex flex-col', containerWidth && '@container')">
    <div
      v-if="error"
      ref="alertElement"
      role="alert"
      tabindex="-1"
      :data-testid="errorTestid"
      class="m-4 flex flex-wrap items-center gap-3 rounded-lg border border-destructive px-4 py-3 text-sm text-destructive"
    >
      <span>{{ error }}</span>
      <Button
        v-if="!forbidden"
        ref="retryButton"
        type="button"
        variant="outline"
        size="sm"
        data-testid="retry"
        @click="retryAndRefocus"
      >
        Spróbuj ponownie
      </Button>
      <slot name="error-actions" />
    </div>

    <template v-if="loaded">
      <div
        v-if="rows.length === 0"
        ref="emptyRegion"
        tabindex="-1"
        data-testid="empty-region"
        class="focus:outline-none"
      >
        <slot name="empty" />
      </div>
      <ul
        v-else-if="cards || tiles"
        ref="cardList"
        :aria-label="label"
        :aria-busy="loading"
        tabindex="-1"
        :class="tiles ? 'grid grid-cols-1 gap-2.5 focus:outline-none md:grid-cols-2 xl:grid-cols-4' : 'flex flex-col divide-y divide-separator focus:outline-none'"
      >
        <li
          v-for="row in rows"
          :key="rowKey(row)"
          :data-testid="rowTestid"
          :class="tiles ? '' : 'px-4 py-3'"
        >
          <slot
            name="card"
            :row="row"
          />
        </li>
      </ul>
      <div
        v-else
        class="relative"
      >
        <div
          ref="region"
          role="region"
          :aria-label="label"
          tabindex="0"
          :aria-busy="loading"
          class="relative overflow-x-auto"
          @scroll="measure"
        >
          <table
            ref="table"
            class="w-full caption-bottom text-sm"
          >
            <TableHeader>
              <!-- The `thead-sm` of the pattern: 11 px bold capitals, 8 px around (18 px at the card edges), `light` at 25%. -->
              <TableRow class="bg-table-head hover:bg-table-head">
                <TableHead
                  v-for="column in columns"
                  :key="column.key"
                  scope="col"
                  :aria-sort="column.sort"
                  :class="
                    cn(
                      'h-auto p-2 text-2xs font-bold whitespace-normal text-foreground uppercase first:pl-4.5 last:pr-4.5',
                      column.align === 'right' && 'text-right',
                      column.hideBelow && hiddenCell(column.hideBelow),
                      column.sticky && STICKY_HEAD,
                    )
                  "
                >
                  <button
                    v-if="column.sortable"
                    type="button"
                    :data-testid="`sort-${column.key}`"
                    class="inline-flex items-center gap-1.5 rounded-sm uppercase hover:text-interface"
                    @click="emit('sort', column.key)"
                  >
                    {{ column.header }}
                    <ArrowUp
                      v-if="column.sort === 'ascending'"
                      class="size-3.25"
                      aria-hidden="true"
                    />
                    <ArrowDown
                      v-else-if="column.sort === 'descending'"
                      class="size-3.25"
                      aria-hidden="true"
                    />
                    <ArrowUpDown
                      v-else
                      class="size-3.25 text-muted-foreground"
                      aria-hidden="true"
                    />
                  </button>
                  <template v-else>
                    {{ column.header }}
                  </template>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody
              v-for="(section, index) in sections"
              :key="`${index}-${section.key}`"
              :class="section.head !== null && 'border-b last:border-b-0'"
            >
              <TableRow
                v-if="section.head !== null"
                :data-testid="groupTestid"
                class="bg-muted/40 hover:bg-muted/40"
              >
                <th
                  scope="rowgroup"
                  :colspan="columns.length"
                  class="px-2.5 py-2 text-left align-middle text-sm font-normal"
                >
                  <slot
                    name="group"
                    :row="section.head"
                  />
                </th>
              </TableRow>
              <TableRow
                v-for="row in section.rows"
                :key="rowKey(row)"
                :data-testid="rowTestid"
                class="group/row hover:bg-table-row-hover"
              >
                <TableCell
                  v-for="column in columns"
                  :key="column.key"
                  :class="cellClass(column)"
                >
                  <div
                    v-if="column.key === mainKey"
                    class="flex items-center gap-3"
                  >
                    <slot
                      name="lead"
                      :row="row"
                    />
                    <div class="min-w-0 flex-1">
                      <slot
                        :name="`cell-${column.key}`"
                        :row="row"
                      />
                      <div
                        v-if="hiddenColumns.length > 0"
                        class="mt-1 flex flex-wrap gap-x-3 text-xs text-muted-foreground"
                      >
                        <span
                          v-for="hidden in hiddenColumns"
                          :key="hidden.key"
                          :data-testid="`line-${hidden.key}`"
                          :class="['md:whitespace-nowrap', hiddenLine(hidden.hideBelow!)]"
                        >{{ hidden.header }}: {{ hidden.text?.(row) }}</span>
                      </div>
                    </div>
                  </div>
                  <slot
                    v-else
                    :name="`cell-${column.key}`"
                    :row="row"
                  />
                </TableCell>
              </TableRow>
            </TableBody>
          </table>
        </div>
        <ScrollEdgeShadows :edges="edges" />
      </div>
    </template>
    <div
      v-else-if="loading && !error"
      data-testid="list-loading"
      :class="tiles ? 'grid grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-4' : 'flex flex-col gap-2 p-4'"
    >
      <Skeleton
        v-for="index in tiles ? 8 : 5"
        :key="index"
        :class="tiles ? 'h-72 rounded-lg' : 'h-12'"
      />
    </div>
  </div>
</template>
