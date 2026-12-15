<script setup lang="ts">
import { Check, FileText, Folder, FolderOpen, Minus, Play } from "lucide-vue-next";
import { TreeItem, TreeRoot } from "reka-ui";
import { computed, ref } from "vue";
import {
  type CatalogGroup,
  type CatalogPermission,
  type GroupState,
  groupState,
  requiredBy,
  toggle,
  toggleGroup,
} from "./permissionTree";

/**
 * The checkable tree of the template's tree view page: a group is a folder with a tri-state checkbox, a permission is a
 * leaf. Enter or Space checks the focused node, the arrows move and open or close a group (Reka `TreeRoot`), a click
 * on the caret only opens or closes. Selection follows `permissionTree.ts`: a required permission is checked with its
 * dependant and says so, a permission the actor lacks is disabled.
 */
const props = withDefaults(
  defineProps<{
    catalog: CatalogGroup[];
    label: string;
    /** Whether the actor may grant the permission; the API answers 403 otherwise. */
    allowed?: (key: string) => boolean;
    disabled?: boolean;
  }>(),
  { allowed: () => true, disabled: false },
);
const selected = defineModel<string[]>({ required: true });

type Node = { kind: "group"; key: string; group: CatalogGroup } | { kind: "permission"; key: string; permission: CatalogPermission; last: boolean };

const nodes = computed<Node[]>(() => props.catalog.map((group) => ({ kind: "group", key: group.key, group })));
const children = (node: Node): Node[] | undefined =>
  node.kind === "group"
    ? node.group.permissions.map((permission, index) => ({
        kind: "permission",
        key: permission.key,
        permission,
        last: index === node.group.permissions.length - 1,
      }))
    : undefined;

// Groups with a checked permission start open, so the form shows what the role has without a click.
const expanded = ref(props.catalog.filter((group) => groupState(group, selected.value) !== false).map((group) => group.key));

function stateOf(node: Node): GroupState {
  return node.kind === "group" ? groupState(node.group, selected.value) : selected.value.includes(node.key);
}

function isDisabled(node: Node): boolean {
  if (props.disabled) return true;
  return node.kind === "group" ? node.group.permissions.every((p) => !props.allowed(p.key)) : !props.allowed(node.key);
}

// A branch checks what of it the staff member may give and is unchecked; when all of that is checked, it unchecks it
// (a branch with a permission they lack stays partly checked, so its own state cannot decide).
function check(node: Node) {
  if (isDisabled(node)) return;
  const checked =
    node.kind === "group" ? node.group.permissions.some((p) => props.allowed(p.key) && !selected.value.includes(p.key)) : !selected.value.includes(node.key);
  selected.value =
    node.kind === "group"
      ? toggleGroup(props.catalog, selected.value, node.key, checked, props.allowed)
      : toggle(props.catalog, selected.value, node.key, checked, props.allowed);
}

const fromCaret = (event: Event) => event.target instanceof Element && event.target.closest("[data-caret]") !== null;

/** Selecting a node checks it; Reka's own selection stays unused. A click on the caret only opens or closes. */
function onSelect(event: CustomEvent<{ originalEvent: Event }>, node: Node) {
  event.preventDefault();
  if (!fromCaret(event.detail.originalEvent)) check(node);
}

/** A click on the row checks it without opening it; the caret and the arrow keys open and close. */
function onToggle(event: CustomEvent<{ originalEvent: Event }>) {
  const original = event.detail.originalEvent;
  if (original.type === "click" && !fromCaret(original)) event.preventDefault();
}

const ariaChecked = (node: Node) => {
  const state = stateOf(node);
  return state === "indeterminate" ? "mixed" : String(state);
};
const countOf = (group: CatalogGroup) => group.permissions.filter((p) => selected.value.includes(p.key)).length;
const notes = (node: Node) => (node.kind === "permission" ? requiredBy(props.catalog, selected.value, node.key) : []);
</script>

<template>
  <TreeRoot
    v-slot="{ flattenItems }"
    v-model:expanded="expanded"
    :items="nodes"
    :get-key="(node: Node) => node.key"
    :get-children="children"
    :aria-label="label"
    multiple
    class="flex flex-col rounded-md border border-separator"
    data-testid="permission-tree"
  >
    <TreeItem
      v-for="item in flattenItems"
      v-bind="item.bind"
      :key="item._id"
      as="div"
      :disabled="isDisabled(item.value)"
      :aria-checked="ariaChecked(item.value)"
      :data-permission="item.value.kind === 'permission' ? item.value.key : undefined"
      :data-group="item.value.kind === 'group' ? item.value.key : undefined"
      class="group/row flex min-h-11.5 cursor-pointer items-stretch border-b border-separator pr-4 pl-3 text-sm outline-none last:border-b-0 hover:bg-muted/50 focus-visible:outline-2 focus-visible:-outline-offset-2 data-disabled:cursor-not-allowed"
      @select="(event: CustomEvent<{ originalEvent: Event }>) => onSelect(event, item.value)"
      @toggle="onToggle"
    >
      <!-- The guides of jsTree: the elbow of a leaf, the caret of a folder. -->
      <span
        v-if="item.value.kind === 'permission'"
        class="relative w-6 shrink-0"
        aria-hidden="true"
      >
        <span :class="['absolute top-0 left-1/2 border-l border-dotted border-tree-guide', item.value.last ? 'h-5.5' : 'h-full']" />
        <span class="absolute top-5.5 left-1/2 w-1/2 border-t border-dotted border-tree-guide" />
      </span>
      <span
        v-else
        data-caret
        data-testid="permission-group-toggle"
        class="flex w-6 shrink-0 items-center justify-center"
        aria-hidden="true"
      >
        <Play :class="['size-2 fill-tree-guide text-tree-guide transition-transform duration-150', expanded.includes(item.value.key) && 'rotate-90']" />
      </span>
      <span class="flex min-w-0 flex-1 items-start gap-2 py-3">
        <!-- The checkbox only shows the state: the tree item is the control (aria-checked). -->
        <span
          :data-state="stateOf(item.value) === true ? 'checked' : stateOf(item.value) === 'indeterminate' ? 'indeterminate' : 'unchecked'"
          class="mt-0.75 grid size-4 shrink-0 place-content-center rounded-[4px] border border-input-border bg-card text-interface-foreground group-hover/row:border-input-border-hover group-data-disabled/row:opacity-50 data-[state=checked]:border-interface data-[state=checked]:bg-interface data-[state=indeterminate]:border-interface data-[state=indeterminate]:bg-interface"
          aria-hidden="true"
        >
          <Minus
            v-if="stateOf(item.value) === 'indeterminate'"
            class="size-3"
          />
          <Check
            v-else-if="stateOf(item.value) === true"
            class="size-3"
          />
        </span>
        <FolderOpen
          v-if="item.value.kind === 'group' && expanded.includes(item.value.key)"
          class="mt-0.5 size-4 shrink-0 text-tree-folder"
          aria-hidden="true"
        />
        <Folder
          v-else-if="item.value.kind === 'group'"
          class="mt-0.5 size-4 shrink-0 fill-tree-folder text-tree-folder"
          aria-hidden="true"
        />
        <FileText
          v-else
          class="mt-0.5 size-4 shrink-0 text-tree-leaf"
          aria-hidden="true"
        />
        <span
          v-if="item.value.kind === 'group'"
          class="flex min-w-0 flex-1 flex-wrap items-baseline justify-between gap-x-3"
        >
          <span class="leading-5.5 font-semibold text-heading group-hover/row:text-interface">{{ item.value.group.label }}</span>
          <span
            data-testid="permission-group-count"
            class="text-xs text-muted-foreground tabular-nums"
          >{{ countOf(item.value.group) }} z {{ item.value.group.permissions.length }}</span>
        </span>
        <span
          v-else
          class="flex min-w-0 flex-1 flex-col gap-0.5"
        >
          <span class="leading-5.5 font-medium text-heading group-hover/row:text-interface group-data-disabled/row:text-muted-foreground">{{ item.value.permission.label }}</span>
          <span class="text-xs text-muted-foreground">{{ item.value.permission.description }}</span>
          <span
            v-if="notes(item.value).length > 0"
            data-testid="permission-required-by"
            class="text-xs text-status-info"
          >Wymagane przez: {{ notes(item.value).join(", ") }}</span>
          <span
            v-if="!disabled && !allowed(item.value.key)"
            data-testid="permission-not-allowed"
            class="text-xs text-muted-foreground"
          >Nie masz tego uprawnienia, więc nie możesz go nadać.</span>
        </span>
      </span>
    </TreeItem>
  </TreeRoot>
</template>
