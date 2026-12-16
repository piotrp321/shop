<script setup lang="ts">
import { ChevronDown } from "lucide-vue-next";
import { inject } from "vue";
import { RouterLink, useRoute, useRouter } from "vue-router";
import { reopenList } from "@/composables/listMemory";
import { cn } from "@/lib/utils";
import type { MenuEntry } from "./menu";
import { MENU_CONTEXT } from "./menuContext";

const props = defineProps<{ entry: MenuEntry; depth: number }>();

const injected = inject(MENU_CONTEXT);
if (injected === undefined) {
  throw new Error("AppMenuItem needs the context of AppMenu.");
}
const menu = injected;
const route = useRoute();
const router = useRouter();

/** A click the browser handles itself (a new tab or window, a download): the panel does not navigate nor close the drawer. */
function leftToBrowser(event: MouseEvent): boolean {
  return event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey;
}

/**
 * A choice of an item: the router navigates (a click on the current location is a duplicate it drops; the lists read
 * their filters from the address, so the open list follows the address) and the parent closes the drawer.
 */
function choose(event: MouseEvent, navigate: (event?: MouseEvent) => Promise<unknown>) {
  if (props.entry.kind !== "leaf" || leftToBrowser(event)) {
    return;
  }
  // The item of the list that is open at its own address: the router drops the duplicate, so the list is told to go back to its first page.
  if (route.meta.list === true && typeof route.name === "string" && router.resolve(props.entry.to).fullPath === route.fullPath) {
    reopenList(route.name);
  }
  void navigate(event);
  menu.chosen();
}

// Indentation by level: the items of the second and the third level are set in under their group, the second level
// in line with the label of its group.
/* The values of Paces Minimal (dark sidebar): items 14 px with a 1.25 line height, 5 px radius; sub-items indented by 30 px. */
const ITEM =
  "flex w-full items-center gap-2.5 rounded-[5px] text-left text-sm leading-[1.25] whitespace-nowrap text-sidebar-foreground transition-all hover:text-sidebar-hover focus-visible:bg-sidebar-accent focus-visible:text-sidebar-active focus-visible:outline-none";
const COMPACT = "justify-center px-0";
const itemClass = (depth: number, state: string[]) =>
  menu.compact.value ? cn(ITEM, level(depth), byLevel(state, depth), COMPACT) : cn(ITEM, level(depth), byLevel(state, depth));
const iconClass = () => (menu.compact.value ? "size-5 shrink-0" : "size-4.5 shrink-0");
const labelClass = (grow: boolean) => (menu.compact.value ? "sr-only" : grow ? "flex-1" : "");
const LEVEL = ["px-3 py-2 font-medium", "px-2.5 py-1.75 font-normal"];
const level = (depth: number) => LEVEL[Math.min(depth, LEVEL.length - 1)];
const CURRENT = [
  "aria-[current=page]:bg-sidebar-accent aria-[current=page]:text-sidebar-active",
  "aria-[current=page]:font-medium aria-[current=page]:text-sidebar-hover",
];
const OPEN = ["data-open:bg-sidebar-accent data-open:text-sidebar-active", "data-open:text-sidebar-hover"];
const byLevel = (classes: string[], depth: number) => classes[Math.min(depth, classes.length - 1)];
</script>

<template>
  <li v-if="entry.kind === 'group'">
    <div>
      <button
        type="button"
        :class="itemClass(depth, OPEN)"
        :aria-expanded="menu.isOpen(entry.id) && !menu.compact.value"
        :data-open="menu.isOpen(entry.id) || undefined"
        :aria-controls="menu.regionId(entry.id)"
        @click="menu.toggle(entry.id)"
      >
        <component
          :is="entry.icon"
          v-if="entry.icon"
          :class="iconClass()"
          aria-hidden="true"
        />
        <span :class="labelClass(true)">{{ entry.label }}</span>
        <ChevronDown
          v-if="!menu.compact.value"
          :class="cn('size-3.5 shrink-0 transition-transform', menu.isOpen(entry.id) && 'rotate-180')"
          aria-hidden="true"
        />
      </button>
      <ul
        v-show="menu.isOpen(entry.id) && !menu.compact.value"
        :id="menu.regionId(entry.id)"
        class="mt-1 flex flex-col gap-1 pl-7.5"
      >
        <AppMenuItem
          v-for="child in entry.children"
          :key="child.id"
          :entry="child"
          :depth="depth + 1"
        />
      </ul>
    </div>
  </li>
  <li v-else>
    <RouterLink
      v-slot="{ href, navigate }"
      :to="entry.to"
      custom
    >
      <a
        :href="href"
        :aria-current="menu.currentId.value === entry.id ? 'page' : undefined"
        :class="itemClass(depth, CURRENT)"
        @click="choose($event, navigate)"
      >
        <component
          :is="entry.icon"
          v-if="entry.icon"
          :class="iconClass()"
          aria-hidden="true"
        />
        <span :class="labelClass(false)">{{ entry.label }}</span>
      </a>
    </RouterLink>
  </li>
</template>
