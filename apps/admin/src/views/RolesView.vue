<script setup lang="ts">
import { Plus } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import { toast } from "vue-sonner";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { can } from "@/auth/permissions";
import { focusAfterAction } from "@/lib/focus";
import RoleCard from "@/roles/RoleCard.vue";
import { losingLabel } from "@/roles/labels";
import type { RoleView } from "@/roles/types";
import { useCatalog } from "@/roles/useCatalog";
import { useRoles } from "@/roles/useRoles";
import { useAuthStore } from "@/stores/auth";

/**
 * The roles page of the template: a header with „Dodaj rolę”, then a grid of role cards (one column on a phone, two on a
 * tablet, three from 1280 px, four from 1536 px). A deletion asks first and says how many members lose the role.
 */
const auth = useAuthStore();
const manage = computed(() => can(auth.staff, "staff.roles.manage"));
const { roles, loading, loaded, error, retry, remove } = useRoles();
const { catalog } = useCatalog();

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const removing = ref<RoleView | null>(null);
const confirmOpen = ref(false);
const busy = ref(false);
const removeError = ref<string | null>(null);
let trigger: HTMLElement | null = null;

function askRemove(role: RoleView, from: HTMLElement | null) {
  removing.value = role;
  removeError.value = null;
  trigger = from;
  confirmOpen.value = true;
}

async function confirmRemove() {
  const role = removing.value;
  if (role === null || busy.value) return;
  busy.value = true;
  const outcome = await remove(role);
  busy.value = false;
  if (!outcome.ok) {
    removeError.value = outcome.message;
    return;
  }
  confirmOpen.value = false;
  toast.success(`Rola ${role.name} została usunięta.`);
  await nextTick();
  // The card and its menu are gone: the focus goes to the H1.
  focusAfterAction(trigger, header.value?.heading ?? null);
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      title="Role i uprawnienia"
      :crumbs="[{ label: 'Pracownicy i uprawnienia' }, { label: 'Role i uprawnienia' }]"
    />

    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm text-muted-foreground">
        Rola to zestaw uprawnień. Pracownik może mieć kilka ról i uprawnienia indywidualne; ma sumę ich wszystkich.
      </p>
      <Button
        v-if="manage"
        as-child
        variant="default"
      >
        <RouterLink
          :to="{ name: 'role-new' }"
          data-testid="role-add"
        >
          <Plus aria-hidden="true" />
          Dodaj rolę
        </RouterLink>
      </Button>
    </div>

    <Alert
      v-if="error"
      data-testid="roles-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          variant="outline"
          size="sm"
          :aria-disabled="loading ? 'true' : undefined"
          @click="!loading && retry()"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>

    <div
      v-if="!loaded && loading"
      data-testid="roles-loading"
      class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4"
      aria-busy="true"
    >
      <Skeleton
        v-for="index in 4"
        :key="index"
        class="h-80"
      />
    </div>

    <Card
      v-else-if="loaded && roles.length === 0"
      data-testid="roles-empty"
      class="items-center gap-3 p-8 text-center"
    >
      <p class="text-sm text-muted-foreground">
        Nie ma jeszcze ról.
      </p>
      <Button
        v-if="manage"
        as-child
        variant="default"
      >
        <RouterLink :to="{ name: 'role-new' }">
          <Plus aria-hidden="true" />
          Dodaj pierwszą rolę
        </RouterLink>
      </Button>
    </Card>

    <div
      v-else-if="loaded"
      class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4"
      aria-live="polite"
      :aria-busy="loading ? 'true' : undefined"
    >
      <RoleCard
        v-for="role in roles"
        :key="role.id"
        :role="role"
        :catalog="catalog"
        :manage="manage"
        @remove="askRemove"
      />
    </div>

    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="`Usunąć rolę ${removing?.name ?? ''}?`"
      :description="`${losingLabel(removing?.memberCount ?? 0)} Tego nie da się cofnąć.`"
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
