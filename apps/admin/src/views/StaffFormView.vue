<script setup lang="ts">
import { computed, nextTick, ref } from "vue";
import { RouterLink, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import FormSafetyNotices from "@/components/FormSafetyNotices.vue";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import SaveBar from "@/components/SaveBar.vue";
import UnsavedChangesDialog from "@/components/UnsavedChangesDialog.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Label } from "@/components/ui/label";
import { Skeleton } from "@/components/ui/skeleton";
import { can, type Permission } from "@/auth/permissions";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import PermissionTree from "@/roles/PermissionTree.vue";
import { permissionsLabel } from "@/roles/labels";
import { useCatalog } from "@/roles/useCatalog";
import { useRoles } from "@/roles/useRoles";
import StaffAccountFields from "@/staff/StaffAccountFields.vue";
import { useNewStaffForm } from "@/staff/useNewStaffForm";
import { useAuthStore } from "@/stores/auth";

// What a failed save moves the focus to: the first error mark or field marked invalid, in the order of the document.
const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';
const FOCUSABLE = "input, textarea, select, button, a[href], [tabindex]";

const router = useRouter();
const auth = useAuthStore();

const { form, busy, locked, safety, dirty, canSave, error, errorsAt, save } = useNewStaffForm({
  onSaved: (account) => {
    toast.success(`Konto ${account.username} założone. Zaproszenie wysłane na ${account.email ?? "adres e-mail konta"}.`);
    void router.push({ name: "staff-member", params: { staffId: account.id } });
  },
  onLateSaved: (text) => {
    toast.success(text);
  },
});

// Roles and direct permissions at the creation need `staff.roles.manage` too (the API refuses them otherwise).
const manageRoles = computed(() => can(auth.staff, "staff.roles.manage"));
const { roles, loaded: rolesLoaded, error: rolesError, retry: retryRoles } = useRoles();
const { catalog, error: catalogError } = useCatalog();
const allowed = (key: string) => can(auth.staff, key as Permission);

const root = ref<HTMLElement | null>(null);
const header = ref<InstanceType<typeof PageHeader> | null>(null);

function toggleRole(id: string, checked: boolean | "indeterminate"): void {
  const next = new Set(form.value.roleIds);
  if (checked === true) next.add(id);
  else next.delete(id);
  form.value = { ...form.value, roleIds: [...next].sort() };
}

// A save that succeeds says so in a toast and opens the card of the account (the page focus takes its H1). A save that
// fails moves the focus to the first field with an error, else to the message above the form.
async function submit(): Promise<void> {
  const result = await save();
  if (result === null || result === "success") {
    return;
  }
  await nextTick();
  const target = root.value?.querySelector<HTMLElement>(FIRST_ERROR);
  if (!target) {
    return;
  }
  if (!target.matches(FOCUSABLE)) {
    target.tabIndex = -1;
  }
  target.focus({ preventScroll: true });
  target.scrollIntoView({ block: "center" });
}

const { open: leaveOpen, leave } = useUnsavedChangesGuard(() => dirty.value);
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-3"
  >
    <PageHeader
      ref="header"
      title="Nowy pracownik"
      :crumbs="[{ label: 'Pracownicy i uprawnienia' }, { label: 'Pracownicy', to: { name: 'staff' } }, { label: 'Nowy pracownik' }]"
    />

    <Alert
      v-if="error"
      data-testid="form-error"
      data-form-error
      variant="destructive"
    >
      <AlertDescription>{{ error }}</AlertDescription>
    </Alert>
    <FormSafetyNotices
      :safety="safety"
      :list-to="{ name: 'staff' }"
      list-label="Lista pracowników"
    />

    <!-- While the save runs nothing can be typed: the answer decides what the form is. -->
    <fieldset
      :disabled="locked"
      class="grid min-w-0 gap-3 xl:grid-cols-2 xl:items-start"
    >
      <FormSection
        title="Konto"
        description="Pracownik dostanie e-mail z linkiem do ustawienia hasła; logowanie dwuetapowe skonfiguruje przy pierwszym logowaniu, gdy jest wymagane."
      >
        <StaffAccountFields
          v-model:username="form.username"
          v-model:first-name="form.firstName"
          v-model:last-name="form.lastName"
          v-model:email="form.email"
          with-username
          :errors-at="errorsAt"
        />
      </FormSection>

      <div
        v-if="manageRoles"
        class="flex min-w-0 flex-col gap-3"
      >
        <FormSection
          title="Role"
          description="Pracownik ma sumę uprawnień swoich ról i uprawnień indywidualnych. Bez roli i uprawnień zobaczy w panelu tylko informację o braku dostępu."
        >
          <p
            v-for="text in errorsAt('roleIds')"
            :key="text"
            data-form-error
            class="text-sm text-status-danger"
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
                type="button"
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
            data-testid="new-staff-roles"
          >
            <li
              v-for="role in roles"
              :key="role.id"
              class="flex items-start gap-3"
            >
              <Checkbox
                :id="`new-staff-role-${role.id}`"
                :model-value="form.roleIds.includes(role.id)"
                :disabled="!role.canManage && !form.roleIds.includes(role.id)"
                :data-testid="`new-staff-role-${role.name}`"
                class="mt-0.5"
                @update:model-value="(checked) => toggleRole(role.id, checked)"
              />
              <div class="min-w-0 text-sm">
                <Label
                  :for="`new-staff-role-${role.id}`"
                  class="font-medium text-heading"
                >{{ role.name }}</Label>
                <p class="text-xs text-muted-foreground">
                  {{ permissionsLabel(role.permissions.length) }}
                  <template v-if="!role.canManage">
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
            class="text-sm text-status-danger"
          >
            {{ text }}
          </p>
          <Alert
            v-if="catalogError"
            variant="destructive"
          >
            <AlertDescription>{{ catalogError }}</AlertDescription>
          </Alert>
          <Skeleton
            v-else-if="catalog === null"
            class="h-32"
          />
          <PermissionTree
            v-else
            v-model="form.permissions"
            :catalog="catalog"
            :allowed="allowed"
            :disabled="locked"
            label="Uprawnienia indywidualne"
          />
        </FormSection>
      </div>
      <FormSection
        v-else
        title="Role i uprawnienia"
      >
        <p
          data-testid="no-roles-manage"
          class="text-sm text-muted-foreground"
        >
          Konto powstanie bez ról i uprawnień: nadaje je pracownik z uprawnieniem „Zarządzanie rolami”.
        </p>
      </FormSection>
    </fieldset>

    <SaveBar
      creating
      new-label="Nowy pracownik"
      :busy="busy"
      :save-disabled="!canSave"
      @save="submit"
      @cancel="router.push({ name: 'staff' })"
    />

    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="header?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
