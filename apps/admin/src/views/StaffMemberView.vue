<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from "vue";
import { RouterLink, useRoute, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import FormSafetyNotices from "@/components/FormSafetyNotices.vue";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import UnsavedChangesDialog from "@/components/UnsavedChangesDialog.vue";
import { can } from "@/auth/permissions";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import { roleSummary } from "@/layout/account";
import AccessHistory from "@/roles/AccessHistory.vue";
import { useCatalog } from "@/roles/useCatalog";
import StaffAccessPanel from "@/staff/StaffAccessPanel.vue";
import { useStaffAccessForm } from "@/staff/useStaffAccessForm";
import { focusAfterAction } from "@/lib/focus";
import { NO_VALUE } from "@/lib/personalData";
import { ACCOUNT_OPERATIONS, type AccountOperation, runAccountOperation } from "@/staff/accountOperations";
import { fullNameOf, statusBadge, totpBadges } from "@/staff/labels";
import StaffAccountFields from "@/staff/StaffAccountFields.vue";
import { ACCOUNT_SAVED_MESSAGE, useStaffAccountEdit } from "@/staff/useStaffAccountEdit";
import { ENDS_SESSIONS, NOT_FOUND_MESSAGE, type TotpOperation, useStaffMember } from "@/staff/useStaffMember";
import { useAuthStore } from "@/stores/auth";

const route = useRoute();
const router = useRouter();
const staffId = () => String(route.params.staffId);
const { account, loading, error, forbidden, notFound, busy, retry, run } = useStaffMember(staffId);
const edit = useStaffAccountEdit({
  staffId,
  account,
  onSaved: (saved) => {
    account.value = saved;
  },
  onLateSaved: (text) => toast.success(text),
});
const { editing, form: accountForm, locked: accountLocked } = edit;
const auth = useAuthStore();
const { catalog, error: catalogError } = useCatalog();
const access = useStaffAccessForm({ staffId, onLateSaved: (text) => toast.success(text) });
const tab = ref("account");
// A saved change of access is a new history entry: the history tab reads it again when opened.
const historyVersion = ref(0);
const { open: leaveOpen, leave } = useUnsavedChangesGuard(() => access.dirty.value || edit.dirty.value);

// The names, the e-mail, the status and the invitation need `staff.accounts.manage` and the dominance over the account,
// which the API reports on the account (`canManageAccount`).
const accountManage = computed(() => can(auth.staff, "staff.accounts.manage") && account.value?.canManageAccount === true);

// The TOTP operations need `staff.security.manage` and the dominance over the account, which the API reports on the
// account (`canManageSecurity`).
const totpManage = computed(() => can(auth.staff, "staff.security.manage") && account.value?.canManageSecurity === true);

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);
const totpSection = ref<InstanceType<typeof FormSection> | null>(null);
const accountSection = ref<InstanceType<typeof FormSection> | null>(null);
const accountRoot = ref<HTMLElement | null>(null);
const editButton = ref<InstanceType<typeof Button> | null>(null);

// „Edytuj” of the list opens the card with the form (`?edit=account`) once the account is there; the query then goes, so
// a reload or Back does not open it again.
function openEditFromQuery(): void {
  if (route.query.edit !== "account" || account.value === null) {
    return;
  }
  if (accountManage.value) {
    tab.value = "account";
    void startEdit();
  }
  void router.replace({ query: { ...route.query, edit: undefined } });
}
watch(account, openEditFromQuery);
onMounted(openEditFromQuery);

async function startEdit(): Promise<void> {
  edit.start();
  await nextTick();
  accountRoot.value?.querySelector<HTMLElement>("input")?.focus();
}

// After the form closes its buttons are gone: the focus goes to „Edytuj” again.
async function focusEditButton(): Promise<void> {
  await nextTick();
  focusAfterAction(null, elementOf(editButton.value) ?? accountSection.value?.heading ?? null);
}

async function cancelEdit(): Promise<void> {
  if (edit.cancel()) {
    await focusEditButton();
  }
}

const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';

async function saveAccount(): Promise<void> {
  const result = await edit.save();
  if (result === null) {
    return;
  }
  if (result === "success") {
    toast.success(ACCOUNT_SAVED_MESSAGE);
    await focusEditButton();
    return;
  }
  await nextTick();
  const target = accountRoot.value?.querySelector<HTMLElement>(FIRST_ERROR);
  if (target) {
    if (!target.matches("input, button, [tabindex]")) target.tabIndex = -1;
    target.focus({ preventScroll: true });
  }
}

const title = computed(() => {
  if (account.value) {
    return account.value.username;
  }
  if (notFound.value) {
    return "Nie znaleziono pracownika";
  }
  return error.value ? "Nie udało się wczytać pracownika" : "Pracownik";
});
const crumbs = computed(() => [{ label: "Pracownicy i uprawnienia" }, { label: "Pracownicy", to: { name: "staff" } }, { label: account.value?.username ?? "Pracownik" }]);
const showSkeleton = computed(() => account.value === null && loading.value && error.value === null && !notFound.value);
const own = computed(() => account.value !== null && auth.staff?.id === account.value.id);

function elementOf(target: { $el: unknown } | null): HTMLElement | undefined {
  return (target?.$el as HTMLElement | undefined) ?? undefined;
}

// After a retry the button is gone when it worked, so the focus goes to the H1; when it failed again the button stays.
async function retryLoad(): Promise<void> {
  const trigger = elementOf(retryButton.value) ?? null;
  await retry();
  await nextTick();
  focusAfterAction(trigger, header.value?.heading ?? null);
}

const OWN_SESSION = " To Twoje konto: bieżąca sesja też się zakończy i panel przejdzie do logowania.";

/** What the dialog of each operation says (docs/features/admin-totp/spec.md, „Panel”). */
const OPERATIONS: Record<TotpOperation, { title: (username: string) => string; description: string; confirm: string; done: string }> = {
  grant: {
    title: (username) => `Zwolnić ${username} z TOTP?`,
    description:
      "Pracownik będzie logował się samym hasłem, także gdy TOTP jest wymagane. Jego aplikacja uwierzytelniająca zostaje zapisana, rozpoczęta konfiguracja TOTP jest anulowana, a jego sesje trwają dalej.",
    confirm: "Zwolnij z TOTP",
    done: "Pracownik jest zwolniony z TOTP.",
  },
  revoke: {
    title: (username) => `Przywrócić obowiązek TOTP dla ${username}?`,
    description: "Pracownik znowu podlega obowiązkowi TOTP z ustawień logowania, a wszystkie jego sesje się zakończą.",
    confirm: "Przywróć obowiązek TOTP",
    done: "Obowiązek TOTP pracownika jest przywrócony, a jego sesje zakończone.",
  },
  reset: {
    title: (username) => `Zresetować TOTP pracownika ${username}?`,
    description:
      "Aplikacja uwierzytelniająca pracownika zostanie usunięta, a wszystkie jego sesje się zakończą. Gdy TOTP jest wymagane, a pracownik nie ma wyjątku, przy następnym logowaniu skonfiguruje je od nowa.",
    confirm: "Resetuj TOTP",
    done: "TOTP pracownika jest zresetowane, a jego sesje zakończone.",
  },
};

type CardOperation = TotpOperation | AccountOperation;
const isAccountOperation = (operation: CardOperation): operation is AccountOperation => operation in ACCOUNT_OPERATIONS;

const pending = ref<CardOperation | null>(null);
const dialogOpen = ref(false);
const dialogError = ref<string | null>(null);

const dialog = computed(() => {
  const current = pending.value ?? "grant";
  if (isAccountOperation(current)) {
    const operation = ACCOUNT_OPERATIONS[current];
    return { title: operation.title(account.value?.username ?? ""), description: operation.description, confirm: operation.confirm, destructive: operation.destructive, fallback: accountSection.value?.heading ?? null };
  }
  const operation = OPERATIONS[current];
  const endsOwnSession = own.value && ENDS_SESSIONS.has(current);
  return {
    title: operation.title(account.value?.username ?? ""),
    description: endsOwnSession ? operation.description + OWN_SESSION : operation.description,
    confirm: operation.confirm,
    destructive: true,
    fallback: totpSection.value?.heading ?? null,
  };
});

const accountBusy = ref(false);

function ask(operation: CardOperation): void {
  pending.value = operation;
  dialogError.value = null;
  dialogOpen.value = true;
}

async function confirmAccount(operation: AccountOperation): Promise<void> {
  const id = staffId();
  accountBusy.value = true;
  dialogError.value = null;
  const outcome = await runAccountOperation(operation, id);
  accountBusy.value = false;
  if (!outcome.ok) {
    dialogError.value = outcome.message;
    // A failure may leave the operation done in part: the card shows the state of the API again.
    void retry();
    return;
  }
  if (staffId() === id) {
    account.value = outcome.account;
  }
  dialogOpen.value = false;
  toast.success(ACCOUNT_OPERATIONS[operation].done);
}

async function confirm(): Promise<void> {
  const operation = pending.value;
  if (operation === null || busy.value || accountBusy.value) {
    return;
  }
  if (isAccountOperation(operation)) {
    await confirmAccount(operation);
    return;
  }
  const endsOwnSession = own.value && ENDS_SESSIONS.has(operation);
  dialogError.value = null;
  const outcome = await run(operation);
  if (!outcome.ok) {
    dialogError.value = outcome.message;
    // A failure may leave the operation done in part: the card shows the state of the API again.
    void retry();
    return;
  }
  dialogOpen.value = false;
  toast.success(OPERATIONS[operation].done);
  if (endsOwnSession) {
    await auth.logout();
  }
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
      data-testid="not-found"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ NOT_FOUND_MESSAGE }}</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink
            data-testid="to-list"
            :to="{ name: 'staff' }"
          >
            Wróć do listy pracowników
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>

    <Alert
      v-if="error"
      data-testid="staff-member-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          v-if="!forbidden"
          ref="retryButton"
          type="button"
          variant="outline"
          size="sm"
          data-testid="retry"
          @click="retryLoad"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>

    <Skeleton
      v-if="showSkeleton"
      data-testid="staff-member-loading"
      class="h-80 w-full"
    />

    <Tabs
      v-if="account"
      v-model="tab"
      class="flex flex-col gap-3"
    >
      <div class="rounded-lg bg-card">
        <TabsList aria-label="Karta pracownika">
          <TabsTrigger
            value="account"
            data-testid="tab-account"
          >
            Konto
          </TabsTrigger>
          <TabsTrigger
            value="access"
            data-testid="tab-access"
          >
            Role i uprawnienia
          </TabsTrigger>
          <TabsTrigger
            value="history"
            data-testid="tab-history"
          >
            Historia zmian
          </TabsTrigger>
        </TabsList>
      </div>
      <TabsContent value="account">
        <div class="grid gap-3 xl:grid-cols-2 xl:items-start">
          <FormSection
            ref="accountSection"
            title="Konto"
          >
            <template
              v-if="accountManage && !editing"
              #actions
            >
              <Button
                ref="editButton"
                type="button"
                variant="outline"
                data-testid="edit-account"
                @click="startEdit"
              >
                Edytuj
              </Button>
              <Button
                v-if="account.enabled && account.email"
                type="button"
                variant="outline"
                data-testid="send-invitation"
                @click="ask('invite')"
              >
                Wyślij zaproszenie ponownie
              </Button>
              <Button
                v-if="account.enabled"
                type="button"
                variant="outline"
                data-testid="deactivate"
                @click="ask('deactivate')"
              >
                Dezaktywuj
              </Button>
              <Button
                v-else
                type="button"
                variant="outline"
                data-testid="activate"
                @click="ask('activate')"
              >
                Aktywuj
              </Button>
            </template>

            <div
              v-if="editing"
              ref="accountRoot"
              data-testid="account-form"
              class="flex flex-col gap-4"
            >
              <Alert
                v-if="edit.error.value"
                variant="destructive"
                data-form-error
                data-testid="account-form-error"
              >
                <AlertDescription>{{ edit.error.value }}</AlertDescription>
              </Alert>
              <FormSafetyNotices
                :safety="edit.safety"
                :list-to="{ name: 'staff' }"
                list-label="Lista pracowników"
              />
              <p class="text-sm text-muted-foreground">
                Login: <span class="break-all text-heading">{{ account.username }}</span> (nie zmienia się)
              </p>
              <fieldset
                :disabled="accountLocked"
                class="min-w-0"
              >
                <StaffAccountFields
                  v-model:first-name="accountForm.firstName"
                  v-model:last-name="accountForm.lastName"
                  v-model:email="accountForm.email"
                  email-optional
                  :errors-at="edit.errorsAt"
                />
              </fieldset>
              <div class="flex flex-wrap justify-end gap-2">
                <Button
                  type="button"
                  variant="outline"
                  data-testid="cancel-account"
                  :disabled="accountLocked"
                  @click="cancelEdit"
                >
                  Anuluj
                </Button>
                <Button
                  type="button"
                  data-testid="save-account"
                  :aria-disabled="!edit.canSave.value || undefined"
                  @click="saveAccount"
                >
                  Zapisz
                </Button>
              </div>
            </div>

            <dl
              v-else
              data-testid="account"
              class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
            >
              <dt class="text-muted-foreground">
                Login
              </dt>
              <dd
                data-testid="account-username"
                class="min-w-0 break-all"
              >
                {{ account.username }}
              </dd>
              <dt class="text-muted-foreground">
                Imię i nazwisko
              </dt>
              <dd
                data-testid="account-name"
                class="min-w-0 break-words"
              >
                {{ fullNameOf(account) ?? NO_VALUE }}
              </dd>
              <dt class="text-muted-foreground">
                E-mail
              </dt>
              <dd
                data-testid="account-email"
                class="min-w-0 break-all"
              >
                {{ account.email ?? NO_VALUE }}
              </dd>
              <dt class="text-muted-foreground">
                Status
              </dt>
              <dd
                data-testid="account-enabled"
                class="min-w-0"
              >
                <Badge :variant="statusBadge(account).variant">
                  {{ statusBadge(account).label }}
                </Badge>
              </dd>
              <dt class="text-muted-foreground">
                Role
              </dt>
              <dd
                data-testid="account-roles"
                class="min-w-0"
              >
                {{ roleSummary(account).all.join(", ") || NO_VALUE }}
              </dd>
            </dl>
            <p
              v-if="!editing && !account.enabled"
              class="text-sm text-muted-foreground"
            >
              Konto nie może się logować. Role i uprawnienia zostają do aktywacji.
            </p>
            <div
              v-if="!editing && account.testAccount"
              class="flex flex-wrap gap-1"
            >
              <Badge
                data-testid="badge-test"
                variant="info"
              >
                Konto testowe
              </Badge>
            </div>
          </FormSection>

          <FormSection
            ref="totpSection"
            title="Logowanie dwuetapowe"
          >
            <template
              v-if="totpManage"
              #actions
            >
              <Button
                v-if="account.totpExempt"
                type="button"
                variant="outline"
                data-testid="revoke-exemption"
                @click="ask('revoke')"
              >
                Przywróć obowiązek TOTP
              </Button>
              <Button
                v-else
                type="button"
                variant="outline"
                data-testid="grant-exemption"
                @click="ask('grant')"
              >
                Zwolnij z TOTP
              </Button>
              <Button
                v-if="account.totpConfigured"
                type="button"
                variant="outline"
                data-testid="reset-totp"
                @click="ask('reset')"
              >
                Resetuj TOTP
              </Button>
            </template>

            <div
              data-testid="totp-state"
              class="flex flex-wrap gap-1"
            >
              <Badge
                v-for="badge in totpBadges(account)"
                :key="badge.key"
                :data-testid="`badge-${badge.key}`"
                :variant="badge.variant"
              >
                {{ badge.label }}
              </Badge>
            </div>
            <p class="text-sm text-muted-foreground">
              {{
                account.totpExempt
                  ? "Pracownik loguje się samym hasłem, także gdy TOTP jest wymagane."
                  : "Pracownik podlega obowiązkowi TOTP z ustawień logowania."
              }}
            </p>
          </FormSection>
        </div>
      </TabsContent>
      <TabsContent
        value="access"
        :force-mount="true"
        :class="tab === 'access' ? undefined : 'hidden'"
      >
        <StaffAccessPanel
          :access="access"
          :catalog="catalog"
          :catalog-error="catalogError"
          @saved="historyVersion++"
        />
      </TabsContent>
      <TabsContent value="history">
        <div class="rounded-lg bg-card">
          <AccessHistory
            :key="historyVersion"
            :subject="{ type: 'staff', id: account.id }"
            :catalog="catalog"
          />
        </div>
      </TabsContent>
    </Tabs>

    <ConfirmDialog
      v-model:open="dialogOpen"
      :title="dialog.title"
      :description="dialog.description"
      :confirm-label="dialog.confirm"
      :destructive="dialog.destructive"
      :close-on-confirm="false"
      :busy="busy || accountBusy"
      :error="dialogError"
      :fallback-focus="dialog.fallback"
      @confirm="confirm"
    />
    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="header?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
