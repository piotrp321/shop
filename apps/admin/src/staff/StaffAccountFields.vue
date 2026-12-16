<script setup lang="ts">
import { useId } from "vue";
import FormField from "@/components/FormField.vue";
import { Input } from "@/components/ui/input";
import { utf16MaxLength } from "@/lib/textLimit";

/**
 * The fields of a staff account (docs/features/staff-admin/spec.md, „Panel”): the login (only for a new account: it never
 * changes), the first and the last name and the e-mail. The rules are the API's; the hints say them and its 422 or 409
 * lands at the field (`errorsAt`). The form around locks the fields (a `fieldset`) while its request runs.
 */
const props = withDefaults(defineProps<{ withUsername?: boolean; emailOptional?: boolean; errorsAt: (path: string) => string[] }>(), {
  withUsername: false,
  emailOptional: false,
});

const username = defineModel<string>("username", { default: "" });
const firstName = defineModel<string>("firstName", { required: true });
const lastName = defineModel<string>("lastName", { required: true });
const email = defineModel<string>("email", { required: true });

const NAME_MAX = 100;
const USERNAME_MAX = 50;
const EMAIL_MAX = 254;

const ids = { username: useId(), firstName: useId(), lastName: useId(), email: useId() };
</script>

<template>
  <div class="grid gap-4 md:grid-cols-2">
    <FormField
      v-if="props.withUsername"
      :control-id="ids.username"
      label="Login"
      :errors="errorsAt('username')"
      error-testid="username-error"
      class="md:col-span-2"
    >
      <template #default="{ describedBy, invalid }">
        <Input
          :id="ids.username"
          v-model="username"
          data-testid="username-input"
          autocomplete="off"
          autocapitalize="none"
          spellcheck="false"
          :maxlength="USERNAME_MAX"
          :aria-invalid="invalid ? 'true' : undefined"
          :aria-describedby="describedBy"
        />
      </template>
      <template #hint>
        3–50 znaków: litery bez polskich znaków, cyfry, kropka, podkreślenie i myślnik; na początku litera albo cyfra. Loginu nie da się później zmienić.
      </template>
    </FormField>
    <FormField
      :control-id="ids.firstName"
      label="Imię"
      :errors="errorsAt('firstName')"
      error-testid="first-name-error"
    >
      <template #default="{ describedBy, invalid }">
        <Input
          :id="ids.firstName"
          v-model="firstName"
          data-testid="first-name-input"
          autocomplete="off"
          :maxlength="utf16MaxLength(NAME_MAX)"
          :aria-invalid="invalid ? 'true' : undefined"
          :aria-describedby="describedBy"
        />
      </template>
    </FormField>
    <FormField
      :control-id="ids.lastName"
      label="Nazwisko"
      :errors="errorsAt('lastName')"
      error-testid="last-name-error"
    >
      <template #default="{ describedBy, invalid }">
        <Input
          :id="ids.lastName"
          v-model="lastName"
          data-testid="last-name-input"
          autocomplete="off"
          :maxlength="utf16MaxLength(NAME_MAX)"
          :aria-invalid="invalid ? 'true' : undefined"
          :aria-describedby="describedBy"
        />
      </template>
    </FormField>
    <FormField
      :control-id="ids.email"
      :label="props.emailOptional ? 'E-mail (opcjonalnie)' : 'E-mail'"
      :errors="errorsAt('email')"
      error-testid="email-error"
      class="md:col-span-2"
    >
      <template #default="{ describedBy, invalid }">
        <Input
          :id="ids.email"
          v-model="email"
          type="email"
          data-testid="email-input"
          autocomplete="off"
          :maxlength="EMAIL_MAX"
          :aria-invalid="invalid ? 'true' : undefined"
          :aria-describedby="describedBy"
        />
      </template>
      <template #hint>
        {{
          props.emailOptional
            ? "Na ten adres idzie zaproszenie. Puste pole usuwa adres: konto nie dostanie wtedy zaproszenia."
            : "Na ten adres pracownik dostanie zaproszenie z linkiem do ustawienia hasła."
        }}
      </template>
    </FormField>
  </div>
</template>
