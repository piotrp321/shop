{{/*
The files of the job keycloak-config (D9): the data of the ConfigMap keycloak-realms, mounted at /realms. Per realm:

  <realm>.json              the realm file of the repository without the section `users` (the demo accounts must not
                            exist in the cluster) and with the addresses of this environment; the job creates the realm
                            from it, or adds what is missing to an existing one (partialImport, existing resources skipped)
  <realm>.settings.json     the values of the realm the job sets on every run: the SMTP of keycloak.mail and the
                            passwordPolicy and the loginTheme of the realm file (an existing realm does not take them from the
                            file); for backoffice resetPasswordAllowed is set by the job once the reset flow is safe; for shop
                            also the registration (customerAccounts) and the e-mail verification. The login flow of
                            backoffice is not among them: the job pins it itself once the flow is complete, and never
                            changes the requirement of its TOTP form, which the panel sets (docs/features/admin-totp)
  <realm>.localization.<locale>.json
                            per language of localizationTexts of the realm file, set on every run: the texts of the realm
                            (an import does not change them in an existing realm), with the addresses of this environment
  <realm>.test-account.<login>.json
                            per test account of the panel of the realm file (group panel-test-accounts): its profile (the
                            e-mail and the name, which Keycloak asks for after the password when missing), enabled as
                            keycloak.testAccountsEnabled says, the password ${PANEL_TEST_PASSWORD}; the job creates a
                            missing one from it
  <realm>.client.<id>.json  per client of the realm file, set on every run: redirectUris, webOrigins and the post-logout
                            redirect URIs (the addresses of the domain), for a confidential client its secret, and for a
                            client with a service account serviceAccountsEnabled (the update creates the account when an
                            older import did not)

${STORE_CLIENT_SECRET}, ${BACKOFFICE_API_CLIENT_SECRET}, ${PANEL_TEST_PASSWORD}, ${SMTP_USER} and ${SMTP_PASSWORD} stay placeholders: the job
puts in the values of the secrets, so no secret is in the ConfigMap. The argument is the top-level context.
*/}}
{{- define "shop.keycloak.realmsData" -}}
{{- $smtp := include "shop.keycloak.smtp" . | fromJson -}}
{{- range $realm := list "shop" "backoffice" }}
{{- $text := $.Files.Get (printf "files/realms/%s.json" $realm) }}
{{- $text = replace "${STORE_URL}" (include "shop.url" (dict "root" $ "sub" "")) $text }}
{{- $text = replace "${ADMIN_URL}" (include "shop.url" (dict "root" $ "sub" "admin")) $text }}
{{- $document := fromJson $text }}
{{- range $user := $document.users | default list }}
{{- if has "/panel-test-accounts" ($user.groups | default list) }}
{{- $account := omit $user "credentials" "realmRoles" }}
{{- $_ := set $account "enabled" $.Values.keycloak.testAccountsEnabled }}
{{- $_ := set $account "credentials" (list (dict "type" "password" "value" "${PANEL_TEST_PASSWORD}" "temporary" false)) }}
{{ $realm }}.test-account.{{ $user.username }}.json: |
  {{- toPrettyJson $account | nindent 2 }}
{{- end }}
{{- end }}
{{- $_ := unset $document "users" }}
{{ $realm }}.json: |
  {{- toPrettyJson $document | nindent 2 }}
{{- $settings := dict "smtpServer" $smtp "passwordPolicy" (required (printf "files/realms/%s.json has no passwordPolicy" $realm) $document.passwordPolicy) "loginTheme" (required (printf "files/realms/%s.json has no loginTheme" $realm) $document.loginTheme) }}
{{- if eq $realm "shop" }}
{{- $_ := set $settings "registrationAllowed" $.Values.customerAccounts }}
{{- $_ := set $settings "verifyEmail" true }}
{{- $_ := set $settings "displayName" $document.displayName }}
{{- end }}
{{ $realm }}.settings.json: |
  {{- toPrettyJson $settings | nindent 2 }}
{{- range $locale, $texts := $document.localizationTexts | default dict }}
{{ $realm }}.localization.{{ $locale }}.json: |
  {{- toPrettyJson $texts | nindent 2 }}
{{- end }}
{{- range $client := $document.clients | default list }}
{{- $values := dict "redirectUris" ($client.redirectUris | default list) "webOrigins" ($client.webOrigins | default list) }}
{{- if hasKey $client "secret" }}
{{- $_ := set $values "secret" $client.secret }}
{{- end }}
{{- if $client.serviceAccountsEnabled }}
{{- $_ := set $values "serviceAccountsEnabled" true }}
{{- end }}
{{- $logout := index ($client.attributes | default dict) "post.logout.redirect.uris" }}
{{- if $logout }}
{{- $_ := set $values "attributes" (dict "post.logout.redirect.uris" $logout) }}
{{- end }}
{{ $realm }}.client.{{ $client.clientId }}.json: |
  {{- toPrettyJson $values | nindent 2 }}
{{- end }}
{{- end }}
{{- end }}

{{/*
The SMTP of the realms (smtpServer of a realm in Keycloak): the Mailpit of the cluster or Brevo SMTP with STARTTLS, from
keycloak.mailFrom (default konto@<domain>). JSON; the argument is the top-level context.
*/}}
{{- define "shop.keycloak.smtp" -}}
{{- $smtp := dict "from" (.Values.keycloak.mailFrom | default (printf "konto@%s" .Values.global.domain)) "fromDisplayName" .Values.keycloak.mailFromName "ssl" "false" -}}
{{- if eq .Values.keycloak.mail "brevo" -}}
{{- $_ := merge $smtp (dict "host" .Values.brevo.host "port" (toString .Values.brevo.port) "auth" "true" "starttls" "true" "user" "${SMTP_USER}" "password" "${SMTP_PASSWORD}") -}}
{{- else -}}
{{- $_ := merge $smtp (dict "host" "mailpit" "port" "1025" "auth" "false" "starttls" "false" "user" "" "password" "") -}}
{{- end -}}
{{- toJson $smtp -}}
{{- end }}
