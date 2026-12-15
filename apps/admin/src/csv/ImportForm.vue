<script setup lang="ts">
import { UploadCloud } from "lucide-vue-next";
import { computed, nextTick, ref, watch } from "vue";
import FormField from "@/components/FormField.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { focusAfterAction } from "@/lib/focus";
import { downloadTemplate, type ImportJob, type ImportType, importTypesFor, uploadImport } from "./csvImport";
import type { StaffMe } from "@/stores/auth";

/**
 * The window „Nowy import” (docs/features/csv-transfer/spec.md, P3, I1): the type of data, its template, the file. The
 * file goes in parts straight to the storage (`uploadImport`); the progress is said in a live region. A refused file (its
 * size, its header) is said at the file field and a refused type at the type, everything else in an alert of the
 * window, and the focus goes to the message. Closing the window while the file is sent stops the sending and cancels the
 * job. A started import closes the window and tells the view (`started`); the focus goes back to the button that opened it.
 */
const props = defineProps<{
  staff: StaffMe | null;
  returnFocusTo: HTMLElement | null;
  fallbackFocus: HTMLElement | null;
}>();
const emit = defineEmits<{ started: [job: ImportJob] }>();

const open = defineModel<boolean>("open", { required: true });

const types = computed(() => importTypesFor(props.staff));
const type = ref<ImportType | null>(null);
const file = ref<File | null>(null);
const errors = ref<{ type: string[]; file: string[] }>({ type: [], file: [] });
const message = ref<string | null>(null);
const sending = ref(false);
const sent = ref(0);
const fetchingTemplate = ref(false);
const typeTrigger = ref<InstanceType<typeof SelectTrigger> | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);
const browseButton = ref<{ $el: unknown } | null>(null);
const alert = ref<InstanceType<typeof Alert> | null>(null);
let session = 0;
let upload: AbortController | null = null;

watch(
  open,
  (isOpen) => {
    session++;
    upload?.abort();
    upload = null;
    if (isOpen) {
      type.value = types.value[0]?.value ?? null;
      file.value = null;
      errors.value = { type: [], file: [] };
      message.value = null;
      sending.value = false;
      sent.value = 0;
    }
  },
  { immediate: true },
);

const typeLabel = computed(() => types.value.find((option) => option.value === type.value)?.label);
const decimal = new Intl.NumberFormat("pl-PL", { maximumFractionDigits: 1 });
const megabytes = (bytes: number) => `${decimal.format(bytes / (1024 * 1024))} MB`;
const progress = computed(() => (sending.value && file.value !== null ? `Wysłano ${megabytes(sent.value)} z ${megabytes(file.value.size)}.` : ""));

function selectType(value: unknown): void {
  const option = types.value.find((candidate) => candidate.value === value);
  if (option !== undefined) {
    type.value = option.value;
  }
}

const KILOBYTE = 1024;
const sizeOf = (bytes: number) => (bytes < KILOBYTE * KILOBYTE ? `${decimal.format(bytes / KILOBYTE)} kB` : megabytes(bytes));

// The one way a file becomes the chosen one: the input and the drop zone both end here.
function setFile(chosen: File | null): void {
  file.value = chosen;
  // A dropped file replaces the picked one, so picking the same file again must still give a change.
  if (fileInput.value !== null) {
    fileInput.value.value = "";
  }
  errors.value.file = [];
}

function pickFile(event: Event): void {
  setFile((event.target as HTMLInputElement).files?.[0] ?? null);
}

const dragging = ref(false);
const dropZone = ref<HTMLElement | null>(null);

function dragOver(event: DragEvent): void {
  // Always taken, so a file dropped while sending is ignored instead of opened by the browser in place of the panel.
  event.preventDefault();
  if (!sending.value) {
    dragging.value = true;
  }
}

function dragLeave(event: DragEvent): void {
  if (!dropZone.value?.contains(event.relatedTarget as Node | null)) {
    dragging.value = false;
  }
}

function dropFile(event: DragEvent): void {
  event.preventDefault();
  dragging.value = false;
  if (sending.value) {
    return;
  }
  setFile(event.dataTransfer?.files?.[0] ?? null);
}

function browse(): void {
  if (!sending.value) {
    fileInput.value?.click();
  }
}

function focusFirstOnOpen(event: Event): void {
  event.preventDefault();
  (typeTrigger.value?.$el as HTMLElement | undefined)?.focus();
}

function returnFocus(event: Event): void {
  event.preventDefault();
  focusAfterAction(props.returnFocusTo, props.fallbackFocus);
}

async function focusFirstMessage(): Promise<void> {
  await nextTick();
  if (errors.value.type.length > 0) {
    (typeTrigger.value?.$el as HTMLElement | undefined)?.focus();
  } else if (errors.value.file.length > 0) {
    (browseButton.value?.$el as HTMLElement | undefined)?.focus();
  } else {
    (alert.value?.$el as HTMLElement | undefined)?.focus();
  }
}

async function fetchTemplate(): Promise<void> {
  if (type.value === null || fetchingTemplate.value) {
    return;
  }
  fetchingTemplate.value = true;
  const current = session;
  const failure = await downloadTemplate(type.value);
  if (current !== session) {
    return;
  }
  fetchingTemplate.value = false;
  message.value = failure;
  if (failure !== null) {
    await focusFirstMessage();
  }
}

async function start(): Promise<void> {
  if (sending.value) {
    return;
  }
  errors.value = { type: type.value === null ? ["Wybierz typ importu."] : [], file: file.value === null ? ["Wybierz plik CSV."] : [] };
  message.value = null;
  if (type.value === null || file.value === null) {
    await focusFirstMessage();
    return;
  }
  sending.value = true;
  sent.value = 0;
  const current = session;
  upload = new AbortController();
  const result = await uploadImport(type.value, file.value, (bytes) => {
    if (current === session) {
      sent.value = bytes;
    }
  }, upload.signal);
  if (current !== session) {
    return;
  }
  upload = null;
  sending.value = false;
  if ("job" in result) {
    open.value = false;
    emit("started", result.job);
    return;
  }
  if (result.field === null) {
    message.value = result.error;
  } else {
    errors.value[result.field] = [result.error];
  }
  await focusFirstMessage();
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent
      data-testid="import-dialog"
      class="max-h-[calc(100dvh-2rem)] w-[min(30rem,calc(100vw-2rem))] max-w-none overflow-y-auto sm:max-w-none"
      @open-auto-focus="focusFirstOnOpen"
      @close-auto-focus="returnFocus"
    >
      <DialogHeader>
        <DialogTitle>Nowy import</DialogTitle>
        <DialogDescription>
          Plik CSV w kodowaniu UTF-8 z nagłówkiem jak w szablonie. Przed zmianą danych zobaczysz podsumowanie i zatwierdzisz import.
        </DialogDescription>
      </DialogHeader>
      <form
        class="flex flex-col gap-4"
        novalidate
        @submit.prevent="start"
      >
        <Alert
          v-if="message"
          ref="alert"
          data-testid="import-dialog-error"
          variant="destructive"
          tabindex="-1"
        >
          <AlertDescription>{{ message }}</AlertDescription>
        </Alert>
        <FormField
          control-id="import-type-input"
          label="Typ danych"
          :errors="errors.type"
          error-testid="import-type-error"
        >
          <template #default="{ describedBy, invalid }">
            <div class="flex flex-wrap items-center gap-2">
              <Select
                :model-value="type ?? undefined"
                :disabled="sending"
                @update:model-value="selectType"
              >
                <SelectTrigger
                  id="import-type-input"
                  ref="typeTrigger"
                  data-testid="import-type"
                  class="w-44"
                  :aria-invalid="invalid"
                  :aria-describedby="describedBy"
                >
                  <SelectValue>{{ typeLabel }}</SelectValue>
                </SelectTrigger>
                <SelectContent>
                  <SelectItem
                    v-for="option in types"
                    :key="option.value"
                    :value="option.value"
                  >
                    {{ option.label }}
                  </SelectItem>
                </SelectContent>
              </Select>
              <Button
                type="button"
                variant="outline"
                data-testid="import-template"
                :aria-disabled="fetchingTemplate || type === null ? 'true' : undefined"
                @click="fetchTemplate"
              >
                Pobierz szablon
              </Button>
            </div>
          </template>
        </FormField>
        <FormField
          control-id="import-file-input"
          label="Plik CSV"
          :errors="errors.file"
          error-testid="import-file-error"
        >
          <template #default="{ describedBy, invalid }">
            <div
              ref="dropZone"
              data-testid="import-dropzone"
              :class="[
                'flex flex-col items-center gap-3 rounded-lg border-2 border-dashed p-5 text-center transition-colors focus-within:border-interface',
                dragging ? 'border-interface bg-interface-soft' : 'border-input-border',
              ]"
              @dragenter="dragOver"
              @dragover="dragOver"
              @dragleave="dragLeave"
              @drop="dropFile"
            >
              <span
                class="flex size-11 items-center justify-center rounded-full bg-status-info-soft text-status-info"
                aria-hidden="true"
              >
                <UploadCloud class="size-6" />
              </span>
              <p class="text-lg font-semibold text-heading">
                Upuść plik CSV tutaj
              </p>
              <p class="text-sm text-muted-foreground">
                albo wybierz go z dysku
              </p>
              <Button
                ref="browseButton"
                type="button"
                variant="outline"
                size="sm"
                data-testid="import-browse"
                :aria-invalid="invalid"
                :aria-describedby="describedBy"
                :aria-disabled="sending ? 'true' : undefined"
                @click="browse"
              >
                Wybierz plik
              </Button>
              <p
                v-if="file"
                data-testid="import-chosen-file"
                class="text-sm wrap-anywhere text-foreground"
              >
                {{ file.name }} <span class="whitespace-nowrap text-muted-foreground">({{ sizeOf(file.size) }})</span>
              </p>
              <input
                id="import-file-input"
                ref="fileInput"
                data-testid="import-file"
                type="file"
                accept=".csv,text/csv"
                class="sr-only"
                tabindex="-1"
                :disabled="sending"
                aria-required="true"
                @change="pickFile"
              >
            </div>
          </template>
        </FormField>
        <p
          data-testid="import-progress"
          class="text-sm text-muted-foreground"
          aria-live="polite"
        >
          {{ progress }}
        </p>
        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            data-testid="import-close"
            @click="open = false"
          >
            {{ sending ? "Przerwij" : "Anuluj" }}
          </Button>
          <Button
            type="submit"
            variant="interface"
            data-testid="import-start"
            :aria-disabled="sending ? 'true' : undefined"
          >
            Wyślij plik
          </Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
