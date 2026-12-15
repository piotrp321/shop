<script setup lang="ts">
import { computed, nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import { toast } from "vue-sonner";
import FormSafetyNotices from "@/components/FormSafetyNotices.vue";
import FormSection from "@/components/FormSection.vue";
import SaveBar from "@/components/SaveBar.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Label } from "@/components/ui/label";
import { Skeleton } from "@/components/ui/skeleton";
import { can, type Permission } from "@/auth/permissions";
import PermissionList from "@/roles/PermissionList.vue";
import PermissionTree from "@/roles/PermissionTree.vue";
import { permissionsLabel } from "@/roles/labels";
import type { PermissionGroup, PermissionSource, StaffAccess } from "@/roles/types";
import { useRoles } from "@/roles/useRoles";
import { useAuthStore } from "@/stores/auth";
import type { useStaffAccessForm } from "./useStaffAccessForm";

/**
 * The access tab of the staff card: the roles (checkboxes), the individual permissions (the permission tree) and the
 * effective permissions with where each comes from. The form is the one `useStaffAccessForm` keeps for the card (the
 * card also needs `canManage` for the TOTP buttons). A role the staff member may not hand out (`canManage` of the
 * role) and a permission they do not have are disabled; a superadministrator is shown read-only.
 */
const props = defineProps<{ access: ReturnType<typeof useStaffAccessForm>; catalog: PermissionGroup[] | null; catalogError: string | null }>();
const emit = defineEmits<{ saved: [] }>();

const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';

const auth = useAuthStore();
const { roles, loaded: rolesLoaded, error: rolesError, retry: retryRoles } = useRoles();
const { form, view, loadError, busy, locked, editable, safety, dirty, canSave, message, error, errorsAt, save, discard, retry } = props.access;

const root = ref<HTMLElement | null>(null);
const allowed = (key: string) => can(auth.staff, key as Permission);
const manage = computed(() => can(auth.staff, "staff.roles.manage") && editable.value);

function toggleRole(id: string, checked: boolean | "indeterminate") {
  const next = new Set(form.value.roleIds);
  if (checked === true) next.add(id);
  else next.delete(id);
  form.value = { ...form.value, roleIds: [...next].sort() };
}

function sourceText(source: PermissionSource): string {
  switch (source.type) {
    case "role":
      return `rola ${source.roleName ?? ""}`.trim();
    case "direct":
      return "indywidualne";
    default:
      return "superadministrator";
  }
}

function sourcesOf(current: StaffAccess) {
  const map = new Map(current.effective.map((entry) => [entry.key, entry.sources.map(sourceText).join(", ")]));
  return (key: string) => {
    const text = map.get(key);
    return text === undefined ? null : `Z: ${text}`;
  };
}

async function submit() {
  const result = await save();
  if (result === null) return;
  await nextTick();
  if (result === "success") {
    if (message.value) toast.success(message.value);
    emit("saved");
    return;
  }
  const target = root.value?.querySelector<HTMLElement>(FIRST_ERROR);
  if (target) {
    if (!target.matches("input, button, [tabindex]")) target.tabIndex = -1;
    target.focus({ preventScroll: true });
    target.scrollIntoView({ block: "center" });
  }
}

function discardChanges() {
  discard();
}
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-3"
    data-testid="staff-access"
  >
    <Alert
      v-if="loadError || catalogError"
      variant="destructive"
      data-testid="access-error"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ loadError ?? catalogError }}</span>
        <Button
          variant="outline"
          size="sm"
          @click="retry"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>
    <Skeleton
      v-else-if="view === null || catalog === null"
      data-testid="access-loading"
      class="h-80 w-full"
    />

    <template v-else>
      <Alert
        v-if="view.superAdmin"
        data-testid="access-superadmin"
      >
        <AlertDescription>
          Superadministrator ma wszystkie uprawnienia z roli „admin” w Keycloaku. Panel tylko pokazuje to konto: dostęp
          superadministratora zmienia się poza panelem.
        </AlertDescription>
      </Alert>
      <Alert
        v-else-if="!editable"
        data-testid="access-read-only"
      >
        <AlertDescription>Możesz tylko obejrzeć dostęp tego pracownika: to Twoje konto albo ma uprawnienia, których nie masz.</AlertDescription>
      </Alert>
      <Alert
        v-if="error"
        variant="destructive"
        data-form-error
        data-testid="access-form-error"
      >
        <AlertDescription>{{ error }}</AlertDescription>
      </Alert>
      <FormSafetyNotices
        :safety="safety"
        :list-to="{ name: 'staff' }"
        list-label="Lista pracowników"
      />

      <div
        v-if="!view.superAdmin"
        class="grid gap-3 xl:grid-cols-2 xl:items-start"
      >
        <fieldset
          :disabled="locked || !manage"
          class="flex min-w-0 flex-col gap-3"
        >
          <FormSection
            title="Role"
            description="Pracownik ma sumę uprawnień swoich ról i uprawnień indywidualnych."
          >
            <p
              v-for="text in errorsAt('roleIds')"
              :key="text"
              data-form-error
              class="text-sm text-destructive"
            >
              {{ text }}
            </p>
            <Alert
              v-if="rolesError"
              variant="destructive"
            >
              <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <span>{{ rolesError }}</span>
                <Button
                  variant="outline"
                  size="sm"
                  @click="retryRoles"
                >
                  Spróbuj ponownie
                </Button>
              </AlertDescription>
            </Alert>
            <Skeleton
              v-else-if="!rolesLoaded"
              class="h-32"
            />
            <p
              v-else-if="roles.length === 0"
              class="text-sm text-muted-foreground"
            >
              Nie ma jeszcze ról.
            </p>
            <ul
              v-else
              class="flex flex-col gap-3"
              data-testid="access-roles"
            >
              <li
                v-for="role in roles"
                :key="role.id"
                class="flex items-start gap-3"
              >
                <Checkbox
                  :id="`access-role-${role.id}`"
                  :model-value="form.roleIds.includes(role.id)"
                  :disabled="!manage || (!role.canManage && !form.roleIds.includes(role.id))"
                  :data-testid="`access-role-${role.name}`"
                  class="mt-0.5"
                  @update:model-value="(checked) => toggleRole(role.id, checked)"
                />
                <div class="min-w-0 text-sm">
                  <Label
                    :for="`access-role-${role.id}`"
                    class="font-medium text-heading"
                  >{{ role.name }}</Label>
                  <p class="text-xs text-muted-foreground">
                    {{ permissionsLabel(role.permissions.length) }}
                    <template v-if="manage && !role.canManage">
                      · ma uprawnienia, których nie masz
                    </template>
                  </p>
                </div>
                <RouterLink
                  :to="{ name: 'role', params: { roleId: role.id } }"
                  class="ml-auto shrink-0 text-sm text-interface hover:underline"
                  :aria-label="`Szczegóły roli ${role.name}`"
                >
                  Szczegóły
                </RouterLink>
              </li>
            </ul>
          </FormSection>

          <FormSection
            title="Uprawnienia indywidualne"
            description="Dodatkowe uprawnienia poza rolami. Zaznaczenie uprawnienia zaznacza też te, których ono wymaga."
          >
            <p
              v-for="text in errorsAt('permissions')"
              :key="text"
              data-form-error
              class="text-sm text-destructive"
            >
              {{ text }}
            </p>
            <PermissionTree
              v-if="manage"
              v-model="form.permissions"
              :catalog="catalog"
              :allowed="allowed"
              :disabled="locked"
              label="Uprawnienia indywidualne"
            />
            <PermissionList
              v-else
              :catalog="catalog"
              :keys="view.permissions"
              empty-text="Pracownik nie ma uprawnień indywidualnych."
            />
          </FormSection>
        </fieldset>

        <FormSection
          title="Uprawnienia efektywne"
          :description="`${permissionsLabel(view.effective.length)} z ról i uprawnień indywidualnych (stan zapisany).`"
        >
          <PermissionList
            :catalog="catalog"
            :keys="view.effective.map((entry) => entry.key)"
            :note="sourcesOf(view)"
            empty-text="Pracownik nie ma uprawnień, więc widzi w panelu tylko informację o braku dostępu."
          />
        </FormSection>
      </div>

      <SaveBar
        v-if="manage && dirty"
        :busy="busy"
        :save-disabled="!canSave"
        @save="submit"
        @discard="discardChanges"
      />
    </template>
  </div>
</template>
