<script setup lang="ts">
import { Plus, Trash2 } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { canManageProducts } from "@/auth/permissions";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import FormField from "@/components/FormField.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { type FilterableParameter, type FilterableParameterProblem, useFilterableParameters } from "@/filterable-parameters/useFilterableParameters";
import { focusAfterAction } from "@/lib/focus";
import { useAuthStore } from "@/stores/auth";

// The list is at most 500 names in one answer, in the order of the API (by name without regard to case).
const screen = useFilterableParameters();
const { items, loading, loaded, error, busy } = screen;

// Only hides the actions: the API checks the permission. The roles come from /api/v1/admin/me.
const auth = useAuthStore();
const canManage = computed(() => canManageProducts(auth.staff));

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const headingElement = computed<HTMLElement | null>(() => header.value?.heading ?? null);

const columns = computed<ListColumn<FilterableParameter>[]>(() => [
  { key: "name", header: "Nazwa parametru", main: true },
  ...(canManage.value ? [{ key: "actions", header: "Akcje", align: "right" as const }] : []),
]);

// What the staff member has to read after a change: said in a live region that is always on the page.
const status = ref("");
const formMessage = ref<string | null>(null);
const nameError = ref<string | null>(null);
const name = ref("");
const nameInput = ref<InstanceType<typeof Input> | null>(null);
const messageRegion = ref<InstanceType<typeof Alert> | null>(null);

function show(problem: FilterableParameterProblem) {
  nameError.value = problem.kind === "field" ? problem.message : null;
  formMessage.value = problem.kind === "message" ? problem.message : null;
}

async function add() {
  if (busy.value) {
    return;
  }
  status.value = "";
  formMessage.value = null;
  const typed = name.value.trim();
  if (typed === "") {
    nameError.value = "Podaj nazwę parametru.";
    await nextTick();
    (nameInput.value?.$el as HTMLElement | undefined)?.focus();
    return;
  }
  nameError.value = null;
  const outcome = await screen.add(typed);
  if (outcome.status === "saved") {
    name.value = "";
    status.value = outcome.message;
    return;
  }
  show(outcome.problem);
  await nextTick();
  const target = outcome.problem.kind === "field" ? nameInput.value?.$el : messageRegion.value?.$el;
  (target as HTMLElement | undefined)?.focus();
}

const REMOVE: RowAction[] = [{ key: "remove", label: "Usuń", icon: Trash2 }];

const removing = ref<FilterableParameter | null>(null);
const confirmOpen = ref(false);
const removeError = ref<string | null>(null);
const opener = ref<HTMLElement | null>(null);

function askRemove(row: FilterableParameter, trigger: HTMLElement) {
  opener.value = trigger;
  removing.value = row;
  removeError.value = null;
  confirmOpen.value = true;
}

async function confirmRemove() {
  const current = removing.value;
  if (current === null || busy.value) {
    return;
  }
  removeError.value = null;
  const outcome = await screen.remove(current.name);
  if (outcome.status === "saved") {
    status.value = outcome.message;
    confirmOpen.value = false;
    // The button of the removed row is gone: the focus goes to the heading.
    await nextTick();
    focusAfterAction(opener.value, headingElement.value);
    return;
  }
  removeError.value = outcome.problem.message;
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      title="Parametry filtrowalne"
      :crumbs="[{ label: 'Sklep' }, { label: 'Katalog' }, { label: 'Parametry filtrowalne' }]"
    />

    <Card class="gap-0 py-0">
      <div class="flex flex-col gap-3 border-b border-separator px-4 py-3">
        <p class="text-sm text-muted-foreground">
          Sklep oferuje filtr po każdym parametrze z tej listy (do 500 nazw). Zmiana listy uruchamia w tle przeindeksowanie produktów z tym parametrem:
          sklep pokaże ją po jego zakończeniu, przy pełnym katalogu po kilku minutach.
        </p>
        <div
          role="status"
          aria-live="polite"
          data-testid="filterable-status"
          class="text-sm text-status-success empty:hidden"
        >
          {{ status }}
        </div>
        <Alert
          v-if="formMessage"
          ref="messageRegion"
          role="alert"
          tabindex="-1"
          variant="destructive"
          data-testid="filterable-error"
        >
          <AlertDescription>{{ formMessage }}</AlertDescription>
        </Alert>
        <form
          v-if="canManage"
          class="flex flex-col items-start gap-2 sm:flex-row"
          novalidate
          data-testid="filterable-form"
          @submit.prevent="add"
        >
          <div class="min-w-0 w-full sm:flex-1">
            <FormField
              control-id="filterable-name-input"
              label="Nazwa parametru"
              :errors="nameError === null ? [] : [nameError]"
              error-testid="filterable-name-error"
            >
              <template #default="{ describedBy, invalid }">
                <Input
                  id="filterable-name-input"
                  ref="nameInput"
                  v-model="name"
                  autocomplete="off"
                  maxlength="120"
                  :readonly="busy"
                  :aria-invalid="invalid"
                  :aria-describedby="describedBy"
                  :aria-required="true"
                />
              </template>
              <template #hint>
                Nazwa tak, jak w parametrach produktu, np. Materiał. Bez dwukropka.
              </template>
            </FormField>
          </div>
          <Button
            type="submit"
            variant="interface"
            class="sm:mt-[1.625rem]"
            data-testid="add-filterable"
            :aria-disabled="busy ? 'true' : undefined"
          >
            <Plus aria-hidden="true" />
            Dodaj parametr
          </Button>
        </form>
      </div>

      <DataTable
        label="Lista parametrów filtrowalnych"
        :columns="columns"
        :rows="items"
        :row-key="(row: FilterableParameter) => row.name"
        row-testid="filterable-row"
        error-testid="filterable-list-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="false"
        :retry="screen.load"
      >
        <template #cell-name="{ row }">
          <span
            data-testid="filterable-name"
            class="font-bold wrap-anywhere text-heading"
          >{{ row.name }}</span>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="row.name"
            :actions="REMOVE"
            @select="(_key: string, trigger: HTMLElement) => askRemove(row, trigger)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="false"
            empty-text="Lista jest pusta: sklep nie oferuje filtrów po parametrach."
          />
        </template>
      </DataTable>
    </Card>

    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="`Usunąć parametr „${removing?.name ?? ''}” z filtrów?`"
      description="Sklep przestanie oferować filtr po tym parametrze, gdy zakończy się przeindeksowanie produktów w tle. Parametr można dodać ponownie."
      confirm-label="Usuń parametr"
      destructive
      :close-on-confirm="false"
      :busy="busy"
      :error="removeError"
      :fallback-focus="headingElement"
      @confirm="confirmRemove"
    />
  </div>
</template>
