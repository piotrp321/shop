<script setup lang="ts">
import { computed, nextTick, ref, useId } from "vue";
import { RouterLink, useRoute, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import FormField from "@/components/FormField.vue";
import FormSafetyNotices from "@/components/FormSafetyNotices.vue";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import SaveBar from "@/components/SaveBar.vue";
import UnsavedChangesDialog from "@/components/UnsavedChangesDialog.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import { can, type Permission } from "@/auth/permissions";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import PermissionTree from "@/roles/PermissionTree.vue";
import { useCatalog } from "@/roles/useCatalog";
import { useRoleForm } from "@/roles/useRoleForm";
import { useAuthStore } from "@/stores/auth";

const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';
const FOCUSABLE = "input, textarea, select, button, a[href], [tabindex]";

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const isExisting = computed(() => typeof route.params.roleId === "string");

const { catalog, error: catalogError, retry: retryCatalog } = useCatalog();
const { form: data, view, loaded, loadError, busy, locked, readOnly, safety, dirty, canSave, message, error, errorsAt, save, discard } = useRoleForm({
  roleId: () => (typeof route.params.roleId === "string" ? route.params.roleId : null),
  onSaved: (saved) => {
    void router.push({ name: "role", params: { roleId: saved.id } });
  },
  onLateSaved: (text) => {
    toast.success(text);
  },
});

// A permission the staff member does not have cannot be granted (the dominance rule): the tree shows it disabled.
const allowed = (key: string) => can(auth.staff, key as Permission);

const ids = { name: useId(), description: useId(), tree: useId() };
const root = ref<HTMLElement | null>(null);
const header = ref<InstanceType<typeof PageHeader> | null>(null);
const total = computed(() => catalog.value?.reduce((sum, group) => sum + group.permissions.length, 0) ?? 0);

async function submit(): Promise<void> {
  const result = await save();
  if (result === null) return;
  await nextTick();
  if (result === "success") {
    if (message.value) toast.success(message.value);
    return;
  }
  const target = root.value?.querySelector<HTMLElement>(FIRST_ERROR);
  if (!target) return;
  if (!target.matches(FOCUSABLE)) target.tabIndex = -1;
  target.focus({ preventScroll: true });
  target.scrollIntoView({ block: "center" });
}

async function discardChanges(): Promise<void> {
  const messageHasFocus = discard();
  await nextTick();
  if (!messageHasFocus) header.value?.focus();
}

const { open: leaveOpen, leave } = useUnsavedChangesGuard(() => dirty.value);

const title = computed(() => {
  if (loadError.value) return "Nie udało się wczytać roli";
  return view.value ? `Edycja: ${view.value.name}` : isExisting.value ? "Rola" : "Nowa rola";
});
const crumbs = computed(() => [
  { label: "Pracownicy i uprawnienia" },
  { label: "Role i uprawnienia", to: { name: "roles" } },
  ...(view.value ? [{ label: view.value.name, to: { name: "role", params: { roleId: view.value.id } } }] : []),
  { label: view.value ? "Edycja" : title.value },
]);
const backTo = computed(() => (view.value ? { name: "role", params: { roleId: view.value.id } } : { name: "roles" }));
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-3"
  >
    <PageHeader
      ref="header"
      :title="title"
      :crumbs="crumbs"
    />

    <Alert
      v-if="loadError || catalogError"
      data-testid="load-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ loadError ?? catalogError }}</span>
        <Button
          v-if="!loadError"
          variant="outline"
          size="sm"
          @click="retryCatalog"
        >
          Spróbuj ponownie
        </Button>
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
    <Skeleton
      v-else-if="!loaded || catalog === null"
      data-testid="role-form-loading"
      class="h-80 w-full"
    />

    <template v-else>
      <div class="flex max-w-3xl min-w-0 flex-col gap-3">
        <Alert
          v-if="readOnly"
          data-testid="role-read-only"
        >
          <AlertDescription>Ta rola ma uprawnienia, których nie masz, więc możesz ją tylko obejrzeć.</AlertDescription>
        </Alert>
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
          :list-to="{ name: 'roles' }"
          list-label="Lista ról"
          @restored="header?.focus()"
        />

        <fieldset
          :disabled="locked || readOnly"
          class="flex min-w-0 flex-col gap-3"
        >
          <FormSection title="Rola">
            <FormField
              :control-id="ids.name"
              label="Nazwa"
              :errors="errorsAt('name')"
              error-testid="name-error"
            >
              <template #default="{ describedBy, invalid }">
                <Input
                  :id="ids.name"
                  v-model="data.name"
                  data-testid="name-input"
                  autocomplete="off"
                  maxlength="80"
                  :aria-invalid="invalid ? 'true' : undefined"
                  :aria-describedby="describedBy"
                />
              </template>
              <template #hint>
                Od 1 do 80 znaków, nazwa nie może się powtarzać.
              </template>
            </FormField>
            <FormField
              :control-id="ids.description"
              label="Opis (opcjonalnie)"
              :errors="errorsAt('description')"
              error-testid="description-error"
            >
              <template #default="{ describedBy, invalid }">
                <Textarea
                  :id="ids.description"
                  v-model="data.description"
                  data-testid="description-input"
                  rows="3"
                  maxlength="500"
                  :aria-invalid="invalid ? 'true' : undefined"
                  :aria-describedby="describedBy"
                />
              </template>
              <template #hint>
                Do 500 znaków: komu i do czego służy rola.
              </template>
            </FormField>
          </FormSection>

          <FormSection
            title="Uprawnienia"
            :description="`Zaznaczone: ${data.permissions.length} z ${total}. Zaznaczenie uprawnienia zaznacza też te, których ono wymaga.`"
          >
            <p
              v-for="text in errorsAt('permissions')"
              :key="text"
              data-form-error
              data-testid="permissions-error"
              class="text-sm text-destructive"
            >
              {{ text }}
            </p>
            <PermissionTree
              :id="ids.tree"
              v-model="data.permissions"
              :catalog="catalog"
              :allowed="allowed"
              :disabled="locked || readOnly"
              label="Uprawnienia roli"
            />
          </FormSection>
        </fieldset>
      </div>

      <SaveBar
        v-if="!readOnly && (dirty || !isExisting)"
        :creating="!isExisting"
        new-label="Nowa rola"
        :busy="busy"
        :save-disabled="!canSave"
        @save="submit"
        @discard="discardChanges"
        @cancel="router.push(backTo)"
      />
    </template>

    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="header?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
