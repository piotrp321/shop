<script setup lang="ts">
import { Check, Clock, EllipsisVertical, Eye, Pencil, ShieldCheck, Trash2, Users } from "lucide-vue-next";
import { computed } from "vue";
import { RouterLink } from "vue-router";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { relativeTime } from "@/notifications/notifications";
import { formatDateTime } from "@/prices/format";
import { type CatalogGroup, permissionLabel } from "./permissionTree";
import { membersLabel, permissionsLabel } from "./labels";
import type { RoleView } from "./types";

/** How many permissions the card lists before „i N kolejnych”, as the four lines of the template's card. */
const LISTED = 4;

/**
 * A role card of the template's roles page: the icon, the name and description, the menu (Szczegóły, Edytuj, Usuń), the
 * first permissions as a check list, the member count, when it changed and „Szczegóły”. Edit and delete are offered
 * only when the staff member may manage roles and the API says this role is theirs to change (`canManage`).
 */
const props = defineProps<{ role: RoleView; catalog: CatalogGroup[] | null; manage: boolean }>();
const emit = defineEmits<{ remove: [role: RoleView, trigger: HTMLElement | null] }>();

const listed = computed(() => props.role.permissions.slice(0, LISTED).map((key) => (props.catalog === null ? key : permissionLabel(props.catalog, key))));
const more = computed(() => Math.max(0, props.role.permissions.length - LISTED));
const editable = computed(() => props.manage && props.role.canManage);
const details = computed(() => ({ name: "role", params: { roleId: props.role.id } }));

function remove() {
  emit("remove", props.role, document.activeElement instanceof HTMLElement ? document.activeElement : null);
}
</script>

<template>
  <Card
    role="group"
    :aria-labelledby="`role-${role.id}`"
    data-testid="role-card"
    class="gap-0 p-5"
  >
    <div class="mb-7.5 flex items-start gap-2">
      <div
        class="mr-4 flex size-12 shrink-0 items-center justify-center rounded-md bg-interface/15 text-interface"
        aria-hidden="true"
      >
        <ShieldCheck class="size-6" />
      </div>
      <div class="min-w-0 flex-1">
        <h2
          :id="`role-${role.id}`"
          data-testid="role-name"
          class="mb-1.25 text-sm font-semibold break-words text-heading"
        >
          {{ role.name }}
        </h2>
        <p class="text-sm break-words hyphens-auto text-muted-foreground">
          {{ role.description || "Bez opisu" }}
        </p>
      </div>
      <DropdownMenu :modal="false">
        <DropdownMenuTrigger as-child>
          <Button
            variant="ghost"
            size="icon"
            class="-mt-1 -mr-2 size-8 shrink-0 text-muted-foreground"
            :aria-label="`Akcje roli ${role.name}`"
            data-testid="role-menu"
          >
            <EllipsisVertical
              class="size-5"
              aria-hidden="true"
            />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem as-child>
            <RouterLink :to="details">
              <Eye aria-hidden="true" />
              Szczegóły
            </RouterLink>
          </DropdownMenuItem>
          <DropdownMenuItem
            v-if="editable"
            as-child
          >
            <RouterLink
              :to="{ name: 'role-edit', params: { roleId: role.id } }"
              data-testid="role-edit"
            >
              <Pencil aria-hidden="true" />
              Edytuj
            </RouterLink>
          </DropdownMenuItem>
          <DropdownMenuItem
            v-if="editable"
            variant="destructive"
            data-testid="role-delete"
            @select="remove"
          >
            <Trash2 aria-hidden="true" />
            Usuń
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>

    <p class="mb-3 text-xs font-semibold text-muted-foreground uppercase">
      {{ permissionsLabel(role.permissions.length) }}
    </p>
    <ul
      class="mb-5 flex flex-col gap-y-3 text-sm"
      data-testid="role-permissions"
    >
      <li
        v-for="label in listed"
        :key="label"
        class="flex items-start gap-3"
      >
        <Check
          class="mt-0.5 size-4 shrink-0 text-status-success"
          aria-hidden="true"
        />
        <span class="min-w-0 break-words">{{ label }}</span>
      </li>
      <li
        v-if="more > 0"
        class="pl-7 text-muted-foreground"
      >
        i {{ more }} kolejnych
      </li>
      <li
        v-if="role.permissions.length === 0"
        class="text-muted-foreground"
      >
        Rola nie ma jeszcze uprawnień.
      </li>
    </ul>

    <p
      class="mt-auto mb-5 flex items-center gap-1.5 text-sm text-muted-foreground"
      data-testid="role-members"
    >
      <Users
        class="size-4"
        aria-hidden="true"
      />
      {{ membersLabel(role.memberCount) }}
    </p>

    <div class="flex flex-wrap items-center justify-between gap-2">
      <span
        class="flex items-center gap-1.5 text-xs text-muted-foreground"
        :title="formatDateTime(role.updatedAt)"
      >
        <Clock
          class="size-3.5"
          aria-hidden="true"
        />
        Zmieniono {{ relativeTime(role.updatedAt) }}
      </span>
      <Button
        as-child
        size="sm"
        variant="outline"
        class="rounded-full border-interface text-interface hover:border-interface hover:bg-interface hover:text-interface-foreground"
      >
        <RouterLink
          :to="details"
          :aria-label="`Szczegóły roli ${role.name}`"
          data-testid="role-details"
        >
          Szczegóły
        </RouterLink>
      </Button>
    </div>
  </Card>
</template>
