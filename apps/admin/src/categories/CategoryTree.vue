<script setup lang="ts">
import { autoScrollForElements, autoScrollWindowForElements } from "@atlaskit/pragmatic-drag-and-drop-auto-scroll/element";
import { combine } from "@atlaskit/pragmatic-drag-and-drop/combine";
import { monitorForElements } from "@atlaskit/pragmatic-drag-and-drop/element/adapter";
import { Check, X } from "lucide-vue-next";
import { TreeRoot } from "reka-ui";
import { computed, onBeforeUnmount, onMounted, provide, ref } from "vue";
import ScrollEdgeShadows from "@/components/list/ScrollEdgeShadows.vue";
import { useScrollEdges } from "@/components/list/useScrollEdges";
import { type CategoryActionKey, TREE_COLUMNS } from "./actions";
import CategoryTreeRow from "./CategoryTreeRow.vue";
import { createDragState, DRAG_STATE, isDraggedCategory } from "./dnd";
import type { CategoryRow, MoveCommand } from "./tree";

/**
 * The tree of the categories (docs/features/admin-features/spec.md, „Ekran „Kategorie””) on the Reka UI `Tree`
 * (`role="tree"`, the arrows move between nodes and open and close them), in the columns of the template's category list.
 * Dragging a node by its handle (Pragmatic drag and drop with the hitbox of a tree) gives the same command as „Przenieś…”,
 * „W górę” and „W dół” and emits it as `move`: before, after or into a node, or left of the last row of a group onto a
 * higher level. The line of the drop starts at the level the category lands on, the helper next to the pointer says
 * whether the drop is allowed (and why not), the region and the window scroll at their edges, a closed node opens after
 * 500 ms under the pointer and Escape cancels. The rows are the tree of the API; the view reloads it after every change.
 */
const props = defineProps<{
  /** The rows shown: the whole tree or what the search left of it. */
  rows: CategoryRow[];
  /** The whole tree: the commands are computed on it. */
  tree: CategoryRow[];
  canManage: boolean;
  dragEnabled: boolean;
  matches: Set<string>;
  storeUrl: string;
}>();
const emit = defineEmits<{ action: [key: CategoryActionKey, row: CategoryRow, trigger: HTMLElement]; move: [command: MoveCommand] }>();

const expanded = defineModel<string[]>("expanded", { required: true });

const getKey = (row: CategoryRow) => row.id;
// A leaf has no children for the tree: an empty list would make it an openable node.
const getChildren = (row: CategoryRow) => (row.children.length > 0 ? row.children : undefined);

// For each node, whether it and each of its ancestors is the last of its siblings: the guides of jsTree.
const lasts = computed(() => {
  const result = new Map<string, boolean[]>();
  const visit = (level: CategoryRow[], above: boolean[]) =>
    level.forEach((row, index) => {
      const own = [...above, index === level.length - 1];
      result.set(row.id, own);
      visit(row.children, own);
    });
  visit(props.rows, []);
  return result;
});

const drag = createDragState();
provide(DRAG_STATE, drag);

function expand(id: string) {
  if (!expanded.value.includes(id)) {
    expanded.value = [...expanded.value, id];
  }
}

const region = ref<HTMLElement | null>(null);
const content = ref<HTMLElement | null>(null);
const { edges, measure } = useScrollEdges(region, content);

let cleanup: (() => void) | null = null;
onMounted(() => {
  cleanup = combine(
    monitorForElements({
      canMonitor: ({ source }) => isDraggedCategory(source.data),
      onDragStart: ({ location }) => {
        drag.x = location.current.input.clientX;
        drag.y = location.current.input.clientY;
      },
      onDrag: ({ location }) => {
        drag.x = location.current.input.clientX;
        drag.y = location.current.input.clientY;
        if (location.current.dropTargets.length === 0) {
          drag.over = null;
        }
      },
      onDrop: ({ location }) => {
        const over = location.current.dropTargets.length > 0 ? drag.over : null;
        drag.id = null;
        drag.over = null;
        if (over?.outcome.kind === "move") {
          emit("move", over.outcome.command);
        }
      },
    }),
    autoScrollForElements({ element: region.value!, canScroll: ({ source }) => isDraggedCategory(source.data) }),
    autoScrollWindowForElements({ canScroll: ({ source }) => isDraggedCategory(source.data) }),
  );
});
onBeforeUnmount(() => cleanup?.());

const helper = computed(() => {
  if (drag.id === null) {
    return null;
  }
  const outcome = drag.over?.outcome ?? { kind: "none" as const };
  return { state: outcome.kind, reason: outcome.kind === "blocked" ? outcome.reason : null };
});
</script>

<template>
  <div class="relative">
    <div
      ref="region"
      role="region"
      aria-label="Drzewo kategorii"
      tabindex="-1"
      class="overflow-x-auto focus:outline-none"
      @scroll="measure"
    >
      <div ref="content">
        <div
          :class="[TREE_COLUMNS, 'border-b border-separator bg-muted text-2xs font-bold tracking-wide text-foreground uppercase']"
          aria-hidden="true"
          data-testid="tree-header"
        >
          <span :class="['py-2.5 pr-2.5', dragEnabled ? 'pl-[calc(1.125rem+1.625rem)]' : 'pl-4.5']">Kategoria</span>
          <span class="px-2.5 py-2.5">Slug</span>
          <span class="px-2.5 py-2.5">Produkty</span>
          <span class="py-2.5 pr-4.5 pl-2.5 text-right">Akcje</span>
        </div>
        <TreeRoot
          v-slot="{ flattenItems }"
          v-model:expanded="expanded"
          :items="rows"
          :get-key="getKey"
          :get-children="getChildren"
          aria-label="Drzewo kategorii"
          class="flex flex-col"
        >
          <CategoryTreeRow
            v-for="item in flattenItems"
            :key="item._id"
            :row="item.value"
            :level="item.level"
            :bind="item.bind"
            :has-children="item.hasChildren"
            :expanded="expanded.includes(item.value.id)"
            :lasts="lasts.get(item.value.id) ?? []"
            :rows="tree"
            :can-manage="canManage"
            :drag-enabled="dragEnabled"
            :matched="matches.has(item.value.id)"
            :store-url="storeUrl"
            @action="(key, row, trigger) => emit('action', key, row, trigger)"
            @expand="expand"
          />
        </TreeRoot>
      </div>
    </div>
    <ScrollEdgeShadows :edges="edges" />
    <Teleport to="body">
      <div
        v-if="helper !== null"
        data-testid="drag-helper"
        :data-state="helper.state"
        :style="{ transform: `translate(${drag.x + 14}px, ${drag.y + 10}px)` }"
        class="pointer-events-none fixed top-0 left-0 z-50 flex max-w-72 flex-col gap-0.5 rounded-sm border border-separator bg-card px-2 py-1 text-sm shadow-md"
      >
        <span class="flex items-center gap-1.5 font-medium text-heading">
          <Check
            v-if="helper.state === 'move'"
            class="size-4 shrink-0 text-status-success"
            aria-hidden="true"
          />
          <X
            v-else-if="helper.state === 'blocked'"
            class="size-4 shrink-0 text-destructive"
            aria-hidden="true"
          />
          {{ drag.name }}
        </span>
        <span
          v-if="helper.reason !== null"
          class="text-xs text-destructive"
        >{{ helper.reason }}</span>
      </div>
    </Teleport>
  </div>
</template>
