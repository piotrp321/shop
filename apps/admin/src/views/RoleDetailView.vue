<script setup lang="ts">
import { Clock, Pencil, ShieldCheck, Trash2, Users } from "lucide-vue-next";
import { computed, ref } from "vue";
import { RouterLink, useRoute, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { can } from "@/auth/permissions";
import { relativeTime } from "@/notifications/notifications";
import { formatDateTime } from "@/prices/format";
import AccessHistory from "@/roles/AccessHistory.vue";
import PermissionList from "@/roles/PermissionList.vue";
import RoleMembers from "@/roles/RoleMembers.vue";
import { losingLabel, membersLabel, permissionsLabel } from "@/roles/labels";
import { useCatalog } from "@/roles/useCatalog";
import { useRole } from "@/roles/useRole";
import { deleteRole } from "@/roles/useRoles";
import { useAuthStore } from "@/stores/auth";

/**
 * The role details of the template: the role card on the left (a quarter from 1024 px), the members table on the
 * right; the history of the role is the second tab of that card.
 */
const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const roleId = computed(() => String(route.params.roleId));
const { role, error, forbidden, notFound, retry, members, addMember, removeMember } = useRole(roleId);
const { catalog } = useCatalog();

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const tab = ref("members");
const manage = computed(() => can(auth.staff, "staff.roles.manage") && role.value?.canManage === true);
const historyVersion = ref(0);

const title = computed(() => role.value?.name ?? (notFound.value ? "Nie znaleźliśmy roli" : "Rola"));
const crumbs = computed(() => [{ label: "Pracownicy i uprawnienia" }, { label: "Role i uprawnienia", to: { name: "roles" } }, { label: title.value }]);

const confirmOpen = ref(false);
const busy = ref(false);
const removeError = ref<string | null>(null);

async function confirmRemove() {
  const current = role.value;
  if (current === null || busy.value) return;
  busy.value = true;
  const outcome = await deleteRole(current);
  busy.value = false;
  if (!outcome.ok) {
    removeError.value = outcome.message;
    return;
  }
  confirmOpen.value = false;
  toast.success(`Rola ${current.name} została usunięta.`);
  await router.push({ name: "roles" });
}

function openRemove() {
  removeError.value = null;
  confirmOpen.value = true;
}

// A change of membership is a new history entry: the tab reads it again when opened.
function membersChanged() {
  historyVersion.value++;
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      :title="title"
      :crumbs="crumbs"
    />

    <Alert
      v-if="notFound"
      data-testid="role-not-found"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>Nie znaleźliśmy tej roli. Mogła zostać usunięta.</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink :to="{ name: 'roles' }">
            Wróć do listy ról
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>
    <Alert
      v-else-if="error"
      data-testid="role-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          v-if="!forbidden"
          variant="outline"
          size="sm"
          @click="retry"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>
    <div
      v-else-if="role === null"
      data-testid="role-loading"
      class="grid grid-cols-1 gap-3 lg:grid-cols-4"
    >
      <Skeleton class="h-96" />
      <Skeleton class="h-96 lg:col-span-3" />
    </div>

    <div
      v-else
      class="grid grid-cols-1 items-start gap-3 lg:grid-cols-4"
    >
      <Card
        class="gap-0 p-5"
        data-testid="role-summary"
      >
        <div class="mb-7.5 flex items-start gap-6">
          <div
            class="flex size-12 shrink-0 items-center justify-center rounded-md bg-interface/15 text-interface"
            aria-hidden="true"
          >
            <ShieldCheck class="size-6" />
          </div>
          <div class="min-w-0">
            <h2 class="mb-1.25 text-sm font-semibold break-words text-heading">
              {{ role.name }}
            </h2>
            <p class="text-sm break-words text-muted-foreground">
              {{ role.description || "Bez opisu" }}
            </p>
          </div>
        </div>

        <p class="mb-3 text-xs font-semibold text-muted-foreground uppercase">
          {{ permissionsLabel(role.permissions.length) }}
        </p>
        <PermissionList
          v-if="catalog"
          class="mb-5"
          :catalog="catalog"
          :keys="role.permissions"
          empty-text="Rola nie ma jeszcze uprawnień."
        />
        <Skeleton
          v-else
          class="mb-5 h-40"
        />

        <p class="mb-3 flex items-center gap-1.5 text-sm text-muted-foreground">
          <Users
            class="size-4"
            aria-hidden="true"
          />
          {{ membersLabel(role.memberCount) }}
        </p>
        <p
          class="mb-5 flex items-center gap-1.5 text-xs text-muted-foreground"
          :title="formatDateTime(role.updatedAt)"
        >
          <Clock
            class="size-3.5"
            aria-hidden="true"
          />
          Zmieniono {{ relativeTime(role.updatedAt) }}
        </p>

        <div
          v-if="manage"
          class="flex flex-wrap gap-2"
        >
          <Button
            as-child
            size="sm"
            variant="outline"
            class="rounded-full border-interface text-interface hover:border-interface hover:bg-interface hover:text-interface-foreground"
          >
            <RouterLink
              :to="{ name: 'role-edit', params: { roleId: role.id } }"
              data-testid="role-edit"
            >
              <Pencil aria-hidden="true" />
              Edytuj rolę
            </RouterLink>
          </Button>
          <Button
            size="sm"
            variant="outline"
            class="rounded-full border-destructive text-destructive hover:border-destructive hover:bg-destructive hover:text-destructive-foreground"
            data-testid="role-delete"
            @click="openRemove"
          >
            <Trash2 aria-hidden="true" />
            Usuń
          </Button>
        </div>
      </Card>

      <Card class="gap-0 py-0 lg:col-span-3">
        <Tabs v-model="tab">
          <TabsList
            class="px-1"
            aria-label="Rola"
          >
            <TabsTrigger
              value="members"
              data-testid="tab-members"
            >
              Członkowie ({{ role.memberCount }})
            </TabsTrigger>
            <TabsTrigger
              value="history"
              data-testid="tab-history"
            >
              Historia zmian
            </TabsTrigger>
          </TabsList>
          <TabsContent value="members">
            <RoleMembers
              :role="role"
              :members="members"
              :manage="manage"
              :add-member="addMember"
              :remove-member="removeMember"
              :fallback-focus="header?.heading ?? null"
              @changed="membersChanged"
            />
          </TabsContent>
          <TabsContent value="history">
            <AccessHistory
              :key="historyVersion"
              :subject="{ type: 'role', id: role.id }"
              :catalog="catalog"
            />
          </TabsContent>
        </Tabs>
      </Card>
    </div>

    <ConfirmDialog
      v-if="role"
      v-model:open="confirmOpen"
      :title="`Usunąć rolę ${role.name}?`"
      :description="`${losingLabel(role.memberCount)} Tego nie da się cofnąć.`"
      confirm-label="Usuń rolę"
      destructive
      :close-on-confirm="false"
      :busy="busy"
      :error="removeError"
      :fallback-focus="header?.heading ?? null"
      @confirm="confirmRemove"
    />
  </div>
</template>
