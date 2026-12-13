<script setup lang="ts">
import { nextTick, ref, watch } from "vue";
import FormField from "@/components/FormField.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { focusAfterAction } from "@/lib/focus";
import type { WarehouseField, WarehouseOutcome, WarehouseProblem } from "./useWarehouseScreen";

export interface WarehouseContactDraft {
  street: string;
  postalCode: string;
  city: string;
  contactPerson: string;
  email: string;
  phone: string;
}

export interface WarehouseDraft extends WarehouseContactDraft {
  code: string;
  name: string;
  priority: string;
}

/** The optional address and contact fields in the order of the window; the API checks every rule of them. */
const CONTACT_FIELDS: readonly { key: keyof WarehouseContactDraft; label: string; autocomplete: string; inputmode?: "email" | "tel"; type?: string }[] = [
  { key: "street", label: "Ulica i numer", autocomplete: "off" },
  { key: "postalCode", label: "Kod pocztowy", autocomplete: "off" },
  { key: "city", label: "Miejscowość", autocomplete: "off" },
  { key: "contactPerson", label: "Osoba kontaktowa", autocomplete: "off" },
  { key: "email", label: "E-mail", autocomplete: "off", inputmode: "email" },
  { key: "phone", label: "Telefon", autocomplete: "off", inputmode: "tel" },
];

/**
 * The window of „Dodaj magazyn” and „Edytuj” (docs/features/warehouses/spec.md, P1): the code (only when adding; when
 * editing it is shown read-only, it never changes), the name, the priority and the optional address and contact data. The panel checks only that the fields are
 * filled and the priority is a whole number (it must send a number); every other rule is the API's. A refusal is said
 * where it belongs: the violations of a 422 at their fields, everything else (a taken code, a changed version, the limit,
 * an unknown result) in an alert of the window, and the focus goes to the first message. The draft stays until the
 * staff member changes it. A save closes the window and tells the view (`saved`), which says it in a toast; the focus
 * goes back to the button that opened the window, or to the heading when it is gone.
 */
const props = defineProps<{
  mode: "create" | "edit";
  /** The label of the warehouse being edited, for the description. */
  subject: string;
  initial: WarehouseDraft;
  submit: (draft: { code: string; name: string; priority: number } & WarehouseContactDraft) => Promise<WarehouseOutcome>;
  returnFocusTo: HTMLElement | null;
  fallbackFocus: HTMLElement | null;
}>();
const emit = defineEmits<{ saved: [message: string] }>();

const open = defineModel<boolean>("open", { required: true });

const code = ref("");
const name = ref("");
const priority = ref("");
const contact = ref<WarehouseContactDraft>({ street: "", postalCode: "", city: "", contactPerson: "", email: "", phone: "" });
const errors = ref<Record<WarehouseField, string[]>>(noErrors());
const message = ref<string | null>(null);
const saving = ref(false);
const codeInput = ref<InstanceType<typeof Input> | null>(null);
const nameInput = ref<InstanceType<typeof Input> | null>(null);
const priorityInput = ref<InstanceType<typeof Input> | null>(null);
const alert = ref<InstanceType<typeof Alert> | null>(null);
function noErrors(): Record<WarehouseField, string[]> {
  return { code: [], name: [], priority: [], street: [], postalCode: [], city: [], contactPerson: [], email: [], phone: [] };
}

// Counts the openings: an answer that comes after the window was closed or opened again is not for this opening.
let session = 0;

watch(
  open,
  (isOpen) => {
    session++;
    if (isOpen) {
      code.value = props.initial.code;
      name.value = props.initial.name;
      priority.value = props.initial.priority;
      contact.value = Object.fromEntries(CONTACT_FIELDS.map(({ key }) => [key, props.initial[key]])) as unknown as WarehouseContactDraft;
      errors.value = noErrors();
      message.value = null;
      saving.value = false;
    }
  },
  { immediate: true },
);

const focusOf = (target: InstanceType<typeof Input> | InstanceType<typeof Alert> | null) => (target?.$el as HTMLElement | undefined)?.focus();

function focusFirstOnOpen(event: Event) {
  event.preventDefault();
  focusOf(props.mode === "create" ? codeInput.value : nameInput.value);
}

function returnFocus(event: Event) {
  event.preventDefault();
  focusAfterAction(props.returnFocusTo, props.fallbackFocus);
}

/** The first message the staff member has to read: the fields in their order, then the alert of the window. */
async function focusFirstMessage() {
  await nextTick();
  if (errors.value.code.length > 0 && props.mode === "create") {
    focusOf(codeInput.value);
  } else if (errors.value.name.length > 0) {
    focusOf(nameInput.value);
  } else if (errors.value.priority.length > 0) {
    focusOf(priorityInput.value);
  } else if (CONTACT_FIELDS.some(({ key }) => errors.value[key].length > 0)) {
    const first = CONTACT_FIELDS.find(({ key }) => errors.value[key].length > 0);
    (document.getElementById(`warehouse-${first?.key}-input`) as HTMLElement | null)?.focus();
  } else {
    focusOf(alert.value);
  }
}

function showProblem(problem: WarehouseProblem) {
  if (problem.kind === "invalid") {
    errors.value = Object.fromEntries(Object.entries(noErrors()).map(([field]) => [field, problem.fields[field as WarehouseField] ?? []])) as Record<WarehouseField, string[]>;
    // A violation of the code while editing has no field to stand at: it goes to the window.
    const codeInWindow = props.mode === "edit" ? (problem.fields.code ?? []) : [];
    const rest = [...codeInWindow, ...(problem.message === null ? [] : [problem.message])];
    message.value = rest.length > 0 ? rest.join(" ") : null;
  } else {
    message.value = problem.message;
  }
}

async function save() {
  if (saving.value) {
    return;
  }
  const draft = { code: code.value.trim(), name: name.value.trim(), priority: priority.value.trim() };
  errors.value = {
    ...noErrors(),
    code: props.mode === "create" && draft.code === "" ? ["Podaj kod magazynu."] : [],
    name: draft.name === "" ? ["Podaj nazwę magazynu."] : [],
    priority: draft.priority === "" ? ["Podaj priorytet."] : /^\d+$/.test(draft.priority) ? [] : ["Priorytet musi być liczbą całkowitą."],
  };
  message.value = null;
  if (Object.values(errors.value).some((list) => list.length > 0)) {
    await focusFirstMessage();
    return;
  }
  saving.value = true;
  const current = session;
  const outcome = await props.submit({ code: draft.code, name: draft.name, priority: Number(draft.priority), ...contact.value });
  if (current !== session) {
    return;
  }
  saving.value = false;
  if (outcome.status === "saved") {
    open.value = false;
    emit("saved", outcome.message);
    return;
  }
  showProblem(outcome.problem);
  await focusFirstMessage();
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent
      data-testid="warehouse-dialog"
      class="max-h-[calc(100dvh-2rem)] w-[min(28rem,calc(100vw-2rem))] max-w-none overflow-y-auto sm:max-w-none"
      @open-auto-focus="focusFirstOnOpen"
      @close-auto-focus="returnFocus"
    >
      <DialogHeader>
        <DialogTitle>{{ mode === "create" ? "Dodaj magazyn" : "Edytuj magazyn" }}</DialogTitle>
        <DialogDescription>
          {{ mode === "create" ? "Kodu magazynu nie można później zmienić." : `${subject}. Kod magazynu się nie zmienia.` }}
        </DialogDescription>
      </DialogHeader>
      <form
        class="flex flex-col gap-4"
        novalidate
        @submit.prevent="save"
      >
        <Alert
          v-if="message"
          ref="alert"
          data-testid="dialog-error"
          variant="destructive"
          tabindex="-1"
        >
          <AlertDescription>{{ message }}</AlertDescription>
        </Alert>
        <fieldset
          :disabled="saving"
          class="flex min-w-0 flex-col gap-4"
        >
          <FormField
            control-id="warehouse-code-input"
            label="Kod"
            :errors="mode === 'create' ? errors.code : []"
            error-testid="code-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                id="warehouse-code-input"
                ref="codeInput"
                v-model="code"
                autocomplete="off"
                autocapitalize="characters"
                spellcheck="false"
                :readonly="mode === 'edit'"
                :aria-invalid="invalid"
                :aria-describedby="describedBy"
                :aria-required="mode === 'create'"
              />
            </template>
            <template
              v-if="mode === 'create'"
              #hint
            >
              Do 20 znaków: litery A–Z, cyfry i myślnik, np. WAW-1. Wielkość liter nie ma znaczenia.
            </template>
          </FormField>
          <FormField
            control-id="warehouse-name-input"
            label="Nazwa"
            :errors="errors.name"
            error-testid="name-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                id="warehouse-name-input"
                ref="nameInput"
                v-model="name"
                autocomplete="off"
                :aria-invalid="invalid"
                :aria-describedby="describedBy"
                :aria-required="true"
              />
            </template>
          </FormField>
          <FormField
            control-id="warehouse-priority-input"
            label="Priorytet"
            :errors="errors.priority"
            error-testid="priority-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                id="warehouse-priority-input"
                ref="priorityInput"
                v-model="priority"
                inputmode="numeric"
                autocomplete="off"
                class="tabular-nums"
                :aria-invalid="invalid"
                :aria-describedby="describedBy"
                :aria-required="true"
              />
            </template>
            <template #hint>
              Wysyłka pobiera sztuki najpierw z magazynu o najniższym priorytecie.
            </template>
          </FormField>
          <FormField
            v-for="field in CONTACT_FIELDS"
            :key="field.key"
            :control-id="`warehouse-${field.key}-input`"
            :label="field.label"
            :errors="errors[field.key]"
            :error-testid="`${field.key}-error`"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                :id="`warehouse-${field.key}-input`"
                v-model="contact[field.key]"
                :autocomplete="field.autocomplete"
                :inputmode="field.inputmode"
                :aria-invalid="invalid"
                :aria-describedby="describedBy"
              />
            </template>
          </FormField>
        </fieldset>
        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            data-testid="cancel-warehouse"
            @click="open = false"
          >
            Anuluj
          </Button>
          <Button
            type="submit"
            variant="interface"
            data-testid="save-warehouse"
            :aria-disabled="saving ? 'true' : undefined"
          >
            {{ mode === "create" ? "Dodaj" : "Zapisz" }}
          </Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
