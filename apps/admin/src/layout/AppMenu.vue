<script setup lang="ts">
import { computed, provide, reactive, toRef, useId, watch } from "vue";
import { useRoute } from "vue-router";
import { useAuthStore } from "@/stores/auth";
import AppMenuItem from "./AppMenuItem.vue";
import { currentLeaf, menuFor } from "./menu";
import { MENU_CONTEXT } from "./menuContext";

/** `compact`: the sidebar is collapsed to icons (docs/features/admin-design/spec.md, „Sidebar zwinięty”). */
const props = withDefaults(defineProps<{ compact?: boolean }>(), { compact: false });
const emit = defineEmits<{ navigate: [] }>();

const auth = useAuthStore();
const route = useRoute();
const instance = useId();

// The roles come from /api/v1/admin/me; until they are known the items that need a role stay hidden.
const sections = computed(() => menuFor(auth.staff));
const current = computed(() => currentLeaf(sections.value, route));

// The groups the staff member opened or the route led into. A group opens when the current item is inside it (on
// entering and on every move), and closes only by its button.
const open = reactive(new Set<string>());
watch(
  current,
  (found) => {
    for (const group of found?.groups ?? []) {
      open.add(group);
    }
  },
  { immediate: true },
);

provide(MENU_CONTEXT, {
  currentId: computed(() => current.value?.leaf.id ?? null),
  compact: toRef(props, "compact"),
  isOpen: (groupId) => open.has(groupId),
  regionId: (groupId) => `${instance}-group-${groupId}`,
  toggle: (groupId) => {
    if (open.has(groupId)) {
      open.delete(groupId);
    } else {
      open.add(groupId);
    }
  },
  chosen: () => emit("navigate"),
});
</script>

<template>
  <!-- The menu of Paces Minimal: 5 px between items, a section title 10 px below the last item of the section above. -->
  <nav
    :class="['flex flex-col gap-3.75 px-2.5 pb-4', compact && 'pt-2']"
    aria-label="Menu główne"
  >
    <div
      v-for="section in sections"
      :key="section.id"
      class="flex flex-col gap-1.25"
    >
      <p
        v-show="!compact"
        data-testid="menu-section"
        class="px-3.5 py-2 text-menu-title font-bold tracking-[0.1em] whitespace-nowrap text-sidebar-section uppercase"
      >
        {{ section.title }}
      </p>
      <ul class="flex flex-col gap-1.25">
        <AppMenuItem
          v-for="entry in section.entries"
          :key="entry.id"
          :entry="entry"
          :depth="0"
        />
      </ul>
    </div>
  </nav>
</template>
