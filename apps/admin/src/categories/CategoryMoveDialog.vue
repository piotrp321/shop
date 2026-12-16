<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from "vue";
import CategoryCombobox, { ROOT_CATEGORY } from "@/components/CategoryCombobox.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Dialog, DialogDescription } from "@/components/ui/dialog";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { focusAfterAction } from "@/lib/focus";
import CategoryDialogFrame from "./CategoryDialogFrame.vue";
import { type CategoryRow, comboboxNodes, findRow, type MoveCommand, moveToCommand, positionOptions, ROOT_PLACE, subtreeIds } from "./tree";
import type { CategoryOutcome } from "./useCategoryScreen";

/**
 * The window of „Przenieś…”, the way to change the place of a category without dragging: the new parent (the top level
 * first, the category with its subtree disabled, the one thing the panel rules out itself) and the place among its
 * children („Na początku”, „Za: …”; the end by default). It opens on the current place. The command is the same as a
 * drop gives; the API decides on everything else (the depth, the slug among the new siblings), and its refusal is said in
 * the alert of the window with the focus on it. A move closes the window and tells the view (`saved`).
 */
const props = defineProps<{
  /** The category, kept from the moment the window opened. */
  row: CategoryRow | null;
  /** Where the category is now, in words („Turystyka › Biwak”, „Poziom główny”). */
  place: string;
  rows: CategoryRow[];
  submit: (command: MoveCommand) => Promise<CategoryOutcome>;
  returnFocusTo: HTMLElement | null;
  fallbackFocus: HTMLElement | null;
}>();
// `stale`: the category changed meanwhile; the tree is reloaded, so the window, built on the old one, closes.
const emit = defineEmits<{ saved: [outcome: Extract<CategoryOutcome, { status: "saved" }>]; stale: [message: string] }>();

const open = defineModel<boolean>("open", { required: true });

const parent = ref<string>(ROOT_CATEGORY);
const position = ref(0);
const message = ref<string | null>(null);
const saving = ref(false);
const alert = ref<InstanceType<typeof Alert> | null>(null);
const submitButton = ref<InstanceType<typeof Button> | null>(null);
let session = 0;
const positionId = useId();

const parentId = computed(() => (parent.value === ROOT_CATEGORY ? null : parent.value));
const nodes = computed(() => comboboxNodes(props.rows));
const disabledIds = computed(() => {
  const found = props.row === null ? null : findRow(props.rows, props.row.id);
  return found === null ? [] : subtreeIds(found.row);
});
const positions = computed(() => (props.row === null ? [] : positionOptions(props.rows, props.row.id, parentId.value)));
const positionText = computed(() => positions.value.find((option) => option.position === position.value)?.label ?? "");
const command = computed(() => (props.row === null ? null : moveToCommand(props.rows, props.row.id, parentId.value, position.value)));

watch(
  open,
  (isOpen) => {
    session++;
    message.value = null;
    saving.value = false;
    const found = isOpen && props.row !== null ? findRow(props.rows, props.row.id) : null;
    parent.value = found?.parent?.id ?? ROOT_CATEGORY;
    position.value = found?.index ?? 0;
  },
  { immediate: true },
);

function chooseParent(value: string | string[] | null) {
  if (typeof value !== "string") {
    return;
  }
  if (value === parent.value) {
    return;
  }
  parent.value = value;
  // A new parent: the end of its children.
  position.value = positions.value[positions.value.length - 1]?.position ?? 0;
}

function returnFocus(event: Event) {
  event.preventDefault();
  focusAfterAction(props.returnFocusTo, props.fallbackFocus);
}

async function save() {
  if (saving.value || command.value === null) {
    return;
  }
  message.value = null;
  // The fieldset is disabled while saving, which would drop the focus of its control on the body.
  (submitButton.value?.$el as HTMLElement | undefined)?.focus();
  saving.value = true;
  const current = session;
  const outcome = await props.submit(command.value);
  if (current !== session) {
    return;
  }
  saving.value = false;
  if (outcome.status === "saved") {
    open.value = false;
    emit("saved", outcome);
    return;
  }
  if (outcome.problem.kind === "modified") {
    open.value = false;
    emit("stale", outcome.problem.message);
    return;
  }
  message.value = outcome.problem.message;
  await nextTick();
  (alert.value?.$el as HTMLElement | undefined)?.focus();
}
</script>

<template>
  <Dialog v-model:open="open">
    <CategoryDialogFrame
      :title="`Przenieś kategorię ${row?.name ?? ''}`"
      testid="move-dialog"
      @close-auto-focus="returnFocus"
    >
      <form @submit.prevent="save">
        <div class="flex flex-col gap-4 p-5">
          <DialogDescription>
            Obecnie: {{ place }}. Kategoria przeniesie się razem z podkategoriami; zmiana kategorii nadrzędnej zmienia jej adres w sklepie (stary przekieruje na nowy).
          </DialogDescription>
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
            class="grid min-w-0 gap-4 sm:grid-cols-2"
          >
            <CategoryCombobox
              label="Kategoria nadrzędna"
              placeholder="Wybierz miejsce"
              :nodes="nodes"
              :model-value="parent"
              :root-label="ROOT_PLACE"
              :disabled-ids="disabledIds"
              @update:model-value="chooseParent"
            />
            <div class="flex flex-col gap-1.5">
              <Label :for="positionId">Pozycja</Label>
              <Select
                :model-value="String(position)"
                @update:model-value="position = Number($event)"
              >
                <SelectTrigger
                  :id="positionId"
                  data-testid="move-position"
                  class="w-full"
                >
                  <SelectValue>{{ positionText }}</SelectValue>
                </SelectTrigger>
                <SelectContent>
                  <SelectItem
                    v-for="option in positions"
                    :key="option.position"
                    :value="String(option.position)"
                  >
                    {{ option.label }}
                  </SelectItem>
                </SelectContent>
              </Select>
            </div>
          </fieldset>
        </div>
        <div class="flex flex-col-reverse gap-2 border-t border-separator p-5 sm:flex-row sm:justify-end">
          <Button
            type="button"
            variant="secondary"
            data-testid="cancel-move"
            @click="open = false"
          >
            Anuluj
          </Button>
          <Button
            ref="submitButton"
            type="submit"
            variant="interface"
            data-testid="move-category"
            :aria-disabled="saving || command === null ? 'true' : undefined"
          >
            Przenieś
          </Button>
        </div>
      </form>
    </CategoryDialogFrame>
  </Dialog>
</template>
