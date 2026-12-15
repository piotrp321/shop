<script setup lang="ts">
import { Check } from "lucide-vue-next";
import { computed } from "vue";
import type { CatalogGroup } from "./permissionTree";

/**
 * Permissions as the check list of the template's role card, under the labels of their catalog groups; `note` adds a
 * line under a permission (where an effective permission comes from). A key the catalog no longer has is left out, as
 * the API leaves it out of the effective set.
 */
const props = defineProps<{
  catalog: CatalogGroup[];
  keys: readonly string[];
  note?: (key: string) => string | null;
  emptyText?: string;
}>();

const groups = computed(() =>
  props.catalog
    .map((group) => ({ key: group.key, label: group.label, permissions: group.permissions.filter((p) => props.keys.includes(p.key)) }))
    .filter((group) => group.permissions.length > 0),
);
</script>

<template>
  <p
    v-if="groups.length === 0"
    class="text-sm text-muted-foreground"
  >
    {{ emptyText ?? "Brak uprawnień." }}
  </p>
  <div
    v-else
    class="flex flex-col gap-4"
    data-testid="permission-list"
  >
    <section
      v-for="group in groups"
      :key="group.key"
      :aria-label="group.label"
    >
      <h3 class="mb-2 text-xs font-semibold text-muted-foreground uppercase">
        {{ group.label }}
      </h3>
      <ul class="flex flex-col gap-y-2.5 text-sm">
        <li
          v-for="permission in group.permissions"
          :key="permission.key"
          :data-permission="permission.key"
          class="flex items-start gap-3"
        >
          <Check
            class="mt-0.5 size-4 shrink-0 text-status-success"
            aria-hidden="true"
          />
          <span class="min-w-0">
            <span class="block break-words">{{ permission.label }}</span>
            <span
              v-if="note?.(permission.key)"
              data-testid="permission-source"
              class="block text-xs text-muted-foreground"
            >{{ note(permission.key) }}</span>
          </span>
        </li>
      </ul>
    </section>
  </div>
</template>
