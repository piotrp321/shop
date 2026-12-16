<script setup lang="ts">
import { ComboboxInput } from "reka-ui";
import { computed, ref, useId } from "vue";
import { getApiClient } from "@/api/client";
import { Combobox, ComboboxAnchor, ComboboxEmpty, ComboboxItem, ComboboxList, ComboboxViewport } from "@/components/ui/combobox";
import { Label } from "@/components/ui/label";
import { useNameSearch } from "@/composables/useNameSearch";

/**
 * The „Aktor” filter of the audit log (docs/features/audit-log/spec.md, D5). The last option always takes the typed
 * text as the id of the actor, also of an account that no longer exists. With `searchStaff` (the permission
 * `staff.view`, which `GET /staff` needs) typing also searches the staff accounts of Keycloak, disabled ones too, and
 * an account found sets the filter by its id with its name. The field empties after a choice: the chosen actor is shown
 * by the chip of the list.
 */
const props = defineProps<{ searchStaff: boolean }>();
const emit = defineEmits<{ select: [id: string, name: string | null] }>();

interface Option {
  id: string;
  name: string | null;
  text: string;
}

const accounts = ref<Option[]>([]);
const searching = ref(false);
const failed = ref(false);
let request = 0;

const { search, hint, reset } = useNameSearch({
  apply: (term) => {
    if (props.searchStaff) {
      void find(term);
    }
  },
});

async function find(term: string | null): Promise<void> {
  const mine = ++request;
  accounts.value = [];
  failed.value = false;
  if (term === null) {
    searching.value = false;
    return;
  }
  searching.value = true;
  try {
    const result = await getApiClient().GET("/api/v1/admin/staff", { params: { query: { q: term, perPage: 10 } } });
    if (mine !== request) {
      return;
    }
    failed.value = !result.data;
    accounts.value = (result.data?.items ?? []).map((account) => {
      const name = [account.firstName, account.lastName].filter(Boolean).join(" ") || null;
      return { id: account.id, name: name ?? account.username, text: name === null ? account.username : `${name} (${account.username})` };
    });
  } catch {
    if (mine === request) {
      failed.value = true;
    }
  } finally {
    if (mine === request) {
      searching.value = false;
    }
  }
}

const typed = computed(() => search.value.trim());
const options = computed<Option[]>(() => (typed.value === "" ? accounts.value : [...accounts.value, { id: typed.value, name: null, text: `Identyfikator: ${typed.value}` }]));
const status = computed(() => {
  if (!props.searchStaff) {
    return null;
  }
  if (hint.value !== null) {
    return hint.value;
  }
  if (searching.value) {
    return "Szukam pracowników…";
  }
  return failed.value ? "Nie udało się wyszukać pracowników." : null;
});

const open = ref(false);
const inputId = useId();
const statusId = useId();

function onUpdate(value: unknown): void {
  const option = options.value.find((candidate) => candidate.id === value);
  if (option !== undefined) {
    emit("select", option.id, option.name);
  }
  reset();
  accounts.value = [];
  open.value = false;
}

function keepFocusInField(event: MouseEvent): void {
  event.preventDefault();
}
</script>

<template>
  <div class="flex flex-col gap-1">
    <Label
      :for="inputId"
      class="sr-only"
    >
      Aktor
    </Label>
    <Combobox
      v-model:open="open"
      :model-value="null"
      :ignore-filter="true"
      @update:model-value="onUpdate"
    >
      <ComboboxAnchor
        class="flex min-h-9.25 items-center gap-1.5 rounded-md border border-input-border bg-card px-3 py-1 has-[input:focus-visible]:outline-2 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-ring"
      >
        <span
          class="shrink-0 text-sm text-muted-foreground"
          aria-hidden="true"
        >Aktor:</span>
        <ComboboxInput
          :id="inputId"
          v-model="search"
          :display-value="() => search"
          data-testid="actor-filter"
          :placeholder="searchStaff ? 'nazwisko albo ID' : 'ID aktora'"
          :aria-describedby="statusId"
          maxlength="100"
          autocomplete="off"
          class="min-w-24 flex-1 bg-transparent py-1 text-sm text-foreground placeholder:text-muted-foreground focus-visible:outline-none"
          @input="open = true"
        />
      </ComboboxAnchor>
      <ComboboxList class="w-(--reka-combobox-trigger-width)">
        <ComboboxViewport class="max-h-72 overflow-y-auto p-1">
          <ComboboxEmpty class="text-muted-foreground">
            {{ searchStaff ? "Wpisz co najmniej 2 znaki." : "Wpisz identyfikator aktora." }}
          </ComboboxEmpty>
          <ComboboxItem
            v-for="option in options"
            :key="option.id + option.text"
            :value="option.id"
            data-testid="actor-option"
            @mousedown="keepFocusInField"
          >
            <span class="break-all">{{ option.text }}</span>
          </ComboboxItem>
        </ComboboxViewport>
      </ComboboxList>
    </Combobox>
    <p
      :id="statusId"
      class="text-xs text-muted-foreground empty:hidden"
      aria-live="polite"
    >
      {{ status ?? "" }}
    </p>
  </div>
</template>
