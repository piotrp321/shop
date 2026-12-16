<script setup lang="ts">
import { combine } from "@atlaskit/pragmatic-drag-and-drop/combine";
import { draggable, dropTargetForElements } from "@atlaskit/pragmatic-drag-and-drop/element/adapter";
import { disableNativeDragPreview } from "@atlaskit/pragmatic-drag-and-drop/element/disable-native-drag-preview";
import { attachInstruction, extractInstruction, type ItemMode } from "@atlaskit/pragmatic-drag-and-drop-hitbox/tree-item";
import { EllipsisVertical, FileText, Folder, FolderOpen, GripVertical, Play } from "lucide-vue-next";
import { useMediaQuery } from "@vueuse/core";
import { TreeItem } from "reka-ui";
import { type ComponentPublicInstance, computed, inject, onBeforeUnmount, ref, watch } from "vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import { buttonVariants } from "@/components/ui/button";
import { ContextMenu, ContextMenuContent, ContextMenuItem, ContextMenuSeparator, ContextMenuTrigger } from "@/components/ui/context-menu";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { type CategoryAction, type CategoryActionKey, categoryActions, TREE_COLUMNS } from "./actions";
import { DRAG_STATE, dropTargetOf, INDENT, isDraggedCategory } from "./dnd";
import { type CategoryRow, formatProductCount } from "./tree";

/**
 * One node of the category tree: a row of the columns of the template's category list, with the node of the template's
 * jsTree in the first column (dotted guides, the toggle, the folder or the document, the name highlighted when selected)
 * and the drag handle of the template's sortable list before it. The context menu (right click, Shift+F10, the menu key)
 * and „Więcej” offer the same actions as the buttons (`categoryActions`).
 */
const props = defineProps<{
  row: CategoryRow;
  /** The level of the node, 1 for a root. */
  level: number;
  /** The item binding of Reka `TreeRoot` (`flattenItems[].bind`). */
  bind: { value: CategoryRow; level: number; [key: string]: unknown };
  hasChildren: boolean;
  expanded: boolean;
  /** For each level from the root down to this node: whether the node of that level is the last of its siblings. */
  lasts: boolean[];
  /** The whole tree: what a drop or a move does is computed on it. */
  rows: CategoryRow[];
  canManage: boolean;
  /** Dragging is on (the staff may change the tree and no search narrows it). */
  dragEnabled: boolean;
  matched: boolean;
  storeUrl: string;
}>();
const emit = defineEmits<{ action: [key: CategoryActionKey, row: CategoryRow, trigger: HTMLElement]; expand: [id: string] }>();

const drag = inject(DRAG_STATE)!;

const item = ref<ComponentPublicInstance | null>(null);
const handle = ref<HTMLElement | null>(null);
const indent = ref<HTMLElement | null>(null);
const more = ref<HTMLElement | null>(null);

const rowElement = () => (item.value?.$el as HTMLElement | undefined) ?? null;

const actions = computed(() => categoryActions(props.rows, props.row, props.storeUrl, props.canManage));
const inline = computed<RowAction[]>(() => actions.value.filter((action) => action.inline).map(({ key, label, icon }) => ({ key, label, icon })));
// The menu items in two groups: everything else, then delete apart, as in the context menu of the template.
const groupsOf = (list: CategoryAction[]) => [list.filter((action) => !action.destructive), list.filter((action) => action.destructive)].filter((group) => group.length > 0);
const menuGroups = computed(() => groupsOf(actions.value));
// From 640 px the row shows the inline actions as buttons, so the "more" menu leaves them out.
const wide = useMediaQuery("(min-width: 640px)");
const moreGroups = computed(() => groupsOf(wide.value ? actions.value.filter((action) => !action.inline) : actions.value));

function choose(action: CategoryAction, trigger: HTMLElement | null) {
  if (action.href === undefined) {
    emit("action", action.key, props.row, trigger ?? rowElement()!);
  }
}

// The hitbox of the tree: the last row of a group lets the pointer left of it choose a higher level; an open node takes
// a drop below it as its first child.
const mode = computed<ItemMode>(() => {
  if (props.hasChildren && props.expanded) {
    return "expanded";
  }
  return props.lasts[props.lasts.length - 1] && props.level > 1 ? "last-in-group" : "standard";
});

const mark = computed(() => {
  const over = drag.over;
  if (over === null || over.rowId !== props.row.id || over.outcome.kind !== "move") {
    return null;
  }
  return { zone: over.zone, level: over.outcome.level };
});
const dropInside = computed(() => mark.value !== null && (mark.value.zone === "inside-first" || mark.value.zone === "inside-last") && drag.over?.targetId === props.row.id);
// The line starts at the guide of the level the category lands on, after the padding of the cell and the handle.
const lineStart = computed(() => (mark.value === null ? 0 : 18 + 26 + (mark.value.level - 1) * INDENT + INDENT / 2));
const lineEdge = computed(() => {
  const zone = mark.value?.zone;
  return zone === "before" ? "top" : zone === "after" ? "bottom" : null;
});
const dragging = computed(() => drag.id === props.row.id);

/** The place of the drop under the pointer, set when it changes. */
function aim({ self, source }: { self: { data: Record<string | symbol, unknown> }; source: { data: Record<string, unknown> } }) {
  const instruction = extractInstruction(self.data);
  if (instruction === null || !isDraggedCategory(source.data)) {
    return;
  }
  const next = dropTargetOf(props.rows, source.data.id, props.row.id, instruction, props.expanded);
  if (JSON.stringify(next) !== JSON.stringify(drag.over)) {
    drag.over = next;
  }
}

let expandTimer: ReturnType<typeof setTimeout> | undefined;
const stopExpanding = () => clearTimeout(expandTimer);

let cleanup: (() => void) | null = null;
function unregister() {
  cleanup?.();
  cleanup = null;
  stopExpanding();
}

watch(
  [() => props.dragEnabled, item, handle, indent],
  () => {
    unregister();
    const element = rowElement();
    if (!props.dragEnabled || element === null || handle.value === null || indent.value === null) {
      return;
    }
    const hitbox = indent.value;
    cleanup = combine(
      draggable({
        element,
        dragHandle: handle.value,
        getInitialData: () => ({ type: "category", id: props.row.id }),
        onGenerateDragPreview: ({ nativeSetDragImage }) => disableNativeDragPreview({ nativeSetDragImage }),
        onDragStart: () => {
          drag.id = props.row.id;
          drag.name = props.row.name;
        },
      }),
      dropTargetForElements({
        element,
        canDrop: ({ source }) => isDraggedCategory(source.data),
        getData: ({ input }) =>
          attachInstruction({ id: props.row.id }, { input, element: hitbox, currentLevel: props.level - 1, indentPerLevel: INDENT, mode: mode.value }),
        onDragEnter: (args) => {
          stopExpanding();
          if (props.hasChildren && !props.expanded && drag.id !== props.row.id) {
            expandTimer = setTimeout(() => emit("expand", props.row.id), 500);
          }
          aim(args);
        },
        onDrag: aim,
        onDragLeave: () => {
          stopExpanding();
          if (drag.over?.rowId === props.row.id) {
            drag.over = null;
          }
        },
        onDrop: stopExpanding,
      }),
    );
  },
  { flush: "post" },
);
onBeforeUnmount(unregister);
</script>

<template>
  <ContextMenu :modal="false">
    <ContextMenuTrigger as-child>
      <TreeItem
        ref="item"
        v-bind="bind"
        as="div"
        :data-category-id="row.id"
        :data-dragging="dragging ? '' : undefined"
        :data-drop="dropInside ? 'inside' : undefined"
        data-testid="category-row"
        :class="[
          TREE_COLUMNS,
          'group/row relative border-b border-separator text-sm outline-none last:border-b-0 hover:bg-muted/50 focus-visible:outline-2 focus-visible:-outline-offset-2 data-dragging:bg-muted',
        ]"
      >
        <div class="flex min-h-11.5 min-w-0 items-stretch pr-2.5 pl-4.5">
          <span
            v-if="dragEnabled"
            ref="handle"
            data-testid="drag-handle"
            class="mr-2.5 flex w-4 shrink-0 cursor-move items-center text-muted-foreground hover:text-interface"
            aria-hidden="true"
          >
            <GripVertical class="size-4" />
          </span>
          <div
            ref="indent"
            class="flex min-w-0 flex-1 items-stretch group-data-dragging/row:opacity-60"
          >
            <!-- The guides of jsTree: a dotted line down every level that has more siblings below, and the elbow of the node. -->
            <span
              v-for="(last, index) in lasts"
              :key="index"
              class="relative w-6 shrink-0"
              aria-hidden="true"
            >
              <template v-if="index < lasts.length - 1">
                <span
                  v-if="!last"
                  class="absolute inset-y-0 left-1/2 border-l border-dotted border-tree-guide"
                />
              </template>
              <template v-else>
                <span :class="['absolute top-0 left-1/2 border-l border-dotted border-tree-guide', last ? 'h-1/2' : 'h-full']" />
                <span class="absolute top-1/2 left-1/2 w-1/2 border-t border-dotted border-tree-guide" />
                <span
                  v-if="hasChildren"
                  class="absolute top-1/2 left-1/2 flex size-4 -translate-1/2 items-center justify-center bg-card group-hover/row:bg-muted"
                  data-testid="category-toggle"
                >
                  <Play :class="['size-2 fill-tree-guide text-tree-guide transition-transform duration-150', expanded && 'rotate-90']" />
                </span>
              </template>
            </span>
            <span class="flex min-w-0 items-center py-3">
              <FolderOpen
                v-if="hasChildren && expanded"
                class="mr-0.5 size-4 shrink-0 text-tree-folder"
                aria-hidden="true"
              />
              <Folder
                v-else-if="hasChildren"
                class="mr-0.5 size-4 shrink-0 fill-tree-folder text-tree-folder"
                aria-hidden="true"
              />
              <FileText
                v-else
                class="mr-0.5 size-4 shrink-0 text-tree-leaf"
                aria-hidden="true"
              />
              <span
                data-testid="category-name"
                :class="[
                  'min-w-0 rounded-sm px-1 leading-5.5 font-medium break-words text-heading transition-colors group-hover/row:text-interface group-data-[selected]/row:bg-interface/15 group-data-[selected]/row:text-interface group-data-[drop=inside]/row:bg-interface/15 group-data-[drop=inside]/row:text-interface',
                  matched && 'bg-interface/15 text-interface',
                ]"
              >{{ row.name }}</span>
            </span>
          </div>
        </div>
        <div
          data-testid="category-slug"
          class="flex min-w-0 items-center px-2.5 py-3 break-all text-muted-foreground"
        >
          {{ row.slug }}
        </div>
        <div class="flex items-center px-2.5 py-3 tabular-nums">
          <RouterLink
            v-if="row.productCount !== null"
            :to="{ name: 'products', query: { category: row.id } }"
            data-testid="category-count"
            :aria-label="`Produkty w kategorii ${row.name}: ${formatProductCount(row.productCount)}`"
            class="text-foreground underline-offset-4 hover:text-interface hover:underline"
            @click.stop
            @keydown.stop
          >
            {{ formatProductCount(row.productCount) }}
          </RouterLink>
          <span
            v-else
            data-testid="category-count"
          >—</span>
        </div>
        <!-- A click or a key in the actions is theirs: it must not open, close or select the node. -->
        <div
          class="flex items-center justify-end gap-1.25 py-2 pr-4.5 pl-2.5"
          @click.stop
          @keydown.stop
        >
          <div class="hidden sm:contents">
            <RowActions
              :name="row.name"
              :actions="inline"
              @select="(key, trigger) => emit('action', key as CategoryActionKey, row, trigger)"
            />
          </div>
          <DropdownMenu :modal="false">
            <DropdownMenuTrigger as-child>
              <button
                ref="more"
                type="button"
                data-testid="action-more"
                :aria-label="`Więcej akcji: ${row.name}`"
                :class="buttonVariants({ variant: 'outline', size: 'icon-sm' })"
              >
                <EllipsisVertical aria-hidden="true" />
              </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
              align="end"
              class="min-w-44"
              data-testid="row-menu"
            >
              <template
                v-for="(group, groupIndex) in moreGroups"
                :key="groupIndex"
              >
                <DropdownMenuSeparator v-if="groupIndex > 0" />
                <template
                  v-for="action in group"
                  :key="action.key"
                >
                  <DropdownMenuItem
                    v-if="action.href !== undefined"
                    as-child
                    :data-testid="`menu-${action.key}`"
                  >
                    <a
                      :href="action.href"
                      target="_blank"
                      rel="noopener"
                      :aria-label="`${action.label}: ${row.name} (otwiera się w nowej karcie)`"
                    >
                      <component
                        :is="action.icon"
                        aria-hidden="true"
                      />
                      {{ action.label }}
                    </a>
                  </DropdownMenuItem>
                  <DropdownMenuItem
                    v-else
                    :data-testid="`menu-${action.key}`"
                    :variant="action.destructive ? 'destructive' : 'default'"
                    @select="choose(action, more)"
                  >
                    <component
                      :is="action.icon"
                      aria-hidden="true"
                    />
                    {{ action.label }}
                  </DropdownMenuItem>
                </template>
              </template>
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
        <span
          v-if="lineEdge !== null"
          data-testid="drop-line"
          :data-edge="lineEdge"
          :style="{ left: `${lineStart}px` }"
          :class="['pointer-events-none absolute right-4.5 z-10 h-0.5 bg-interface', lineEdge === 'top' ? '-top-px' : '-bottom-px']"
          aria-hidden="true"
        >
          <span class="absolute -top-0.75 -left-2 size-2 rounded-full border-2 border-interface bg-card" />
        </span>
      </TreeItem>
    </ContextMenuTrigger>
    <ContextMenuContent
      class="min-w-44"
      data-testid="context-menu"
    >
      <template
        v-for="(group, groupIndex) in menuGroups"
        :key="groupIndex"
      >
        <ContextMenuSeparator v-if="groupIndex > 0" />
        <template
          v-for="action in group"
          :key="action.key"
        >
          <ContextMenuItem
            v-if="action.href !== undefined"
            as-child
            :data-testid="`context-${action.key}`"
          >
            <a
              :href="action.href"
              target="_blank"
              rel="noopener"
              :aria-label="`${action.label}: ${row.name} (otwiera się w nowej karcie)`"
            >
              <component
                :is="action.icon"
                aria-hidden="true"
              />
              {{ action.label }}
            </a>
          </ContextMenuItem>
          <ContextMenuItem
            v-else
            :data-testid="`context-${action.key}`"
            :variant="action.destructive ? 'destructive' : 'default'"
            @select="choose(action, null)"
          >
            <component
              :is="action.icon"
              aria-hidden="true"
            />
            {{ action.label }}
          </ContextMenuItem>
        </template>
      </template>
    </ContextMenuContent>
  </ContextMenu>
</template>
