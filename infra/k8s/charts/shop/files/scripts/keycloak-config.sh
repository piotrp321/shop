#!/bin/sh
# The job `keycloak-config` (D9), with the image of Keycloak (kcadm). For each realm of the files the chart renders in
# REALMS_DIR (templates/_keycloak.tpl):
#   1. a realm that does not exist is created from <realm>.json; in an existing one, partialImport with
#      ifResourceExists=SKIP adds the clients, roles and groups that are missing and leaves the existing ones as they are;
#   2. then, on every run, the values of the configuration are set: <realm>.settings.json (registration, e-mail
#      verification, password policy, SMTP), <realm>.client.<clientId>.json (addresses of the domain, the secrets of the
#      confidential clients, the service account) and <realm>.localization.<locale>.json (the texts of the realm in that
#      language: added or replaced, the others kept);
#   3. in the realm shop, on every run: the account console deletes the account (CUSTOMER-ACCOUNT), so the required
#      action delete_account is enabled and the role delete-account of the client account is in the default roles
#      (partialImport sets neither in an existing realm; the realm file has them for a new one); the client shop-accounts
#      (the account check of the API, docs/features/cluster-isolation/spec.md, D4) has its service account (partialImport does
#      not create the user of a client in an existing realm) with the one role view-users of realm-management;
#   4. in the realm backoffice, on every run, the TOTP of the panel (docs/features/admin-totp/spec.md, "Job"): the roles
#      of the service account of backoffice-api; the login flow $FLOW built when it is missing or incomplete (partialImport
#      does not import flows), with the requirement of its TOTP form taken over from the pinned flow of an older shape;
#      the checks that only a role given directly exempts an account from TOTP; the flow pinned, with every session of
#      the realm ended before and after when the pinning makes TOTP stricter; the older flows removed; CONFIGURE_TOTP
#      not a default action. The requirement of the TOTP form of the pinned flow is the switch of the panel: the job
#      never changes it. The reset of the password (reset credentials) leaves no session: the user logs in again
#      (force-login) through that flow, which asks for the one-time code, and the step that resets the code is off.
#      Then the test accounts of the panel (group panel-test-accounts): the missing ones created, the
#      existing ones left enabled or disabled as they are, with the same password.
# Nothing is ever deleted but the older login flows of backoffice: no user, password or other resource. The secrets (the
# password of the administrator, the secrets of the clients, the password of the test accounts, the SMTP login and key)
# are never arguments of a command and never printed: the bodies go to kcadm on its standard input (-f -) and the password in KC_CLI_PASSWORD.
#
# Environment: KC_BOOTSTRAP_ADMIN_USERNAME, KC_BOOTSTRAP_ADMIN_PASSWORD, STORE_CLIENT_SECRET,
# BACKOFFICE_API_CLIENT_SECRET, KEYCLOAK_ACCOUNTS_CLIENT_SECRET, PANEL_TEST_PASSWORD (the password of a test account of the panel the job
# creates), and SMTP_USER and SMTP_PASSWORD when the realms send through Brevo; KCADM, REALMS_DIR and
# KEYCLOAK_URL default to the job's.
set -eu

kcadm="${KCADM:-/opt/keycloak/bin/kcadm.sh}"
realms_dir="${REALMS_DIR:-/realms}"
server="${KEYCLOAK_URL:-http://keycloak:8080}"

umask 077
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# The value as the content of a JSON string: backslashes and double quotes escaped.
json_escape() {
  rest="$1" escaped=""
  while :; do
    case "$rest" in
      *[\\\"]*)
        before="${rest%%[\\\"]*}"
        rest="${rest#"$before"}"
        escaped="$escaped$before\\${rest%"${rest#?}"}"
        rest="${rest#?}"
        ;;
      *) break ;;
    esac
  done
  printf '%s' "$escaped$rest"
}

# with_secrets <file>: prints the file with the placeholders replaced by the JSON-escaped values of the variables. A
# placeholder whose variable is not set, or any other placeholder ${NAME} left, stops the job before any change: a client must never
# be created with the placeholder as its secret.
with_secrets() {
  text="$(cat "$1")"
  for variable in STORE_CLIENT_SECRET BACKOFFICE_API_CLIENT_SECRET KEYCLOAK_ACCOUNTS_CLIENT_SECRET PANEL_TEST_PASSWORD SMTP_USER SMTP_PASSWORD; do
    placeholder="\${$variable}"
    case "$text" in *"$placeholder"*) ;; *) continue ;; esac
    eval "value=\${$variable:-}"
    # shellcheck disable=SC2154 # set by the eval above
    if [ -z "$value" ]; then
      echo "keycloak-config: $1 needs $variable, which is not set" >&2
      return 1
    fi
    value="$(json_escape "$value")"
    replaced=""
    while :; do
      case "$text" in
        *"$placeholder"*)
          replaced="$replaced${text%%"$placeholder"*}$value"
          text="${text#*"$placeholder"}"
          ;;
        *) break ;;
      esac
    done
    text="$replaced$text"
  done
  # A placeholder of a variable is in capitals; ${role_...} are message keys of Keycloak.
  if printf '%s' "$text" | grep -q '[$]{[A-Z][A-Z0-9_]*}'; then
    echo "keycloak-config: $1 has a placeholder of a variable the job does not fill" >&2
    return 1
  fi
  printf '%s' "$text"
}

# Every body is prepared before the first change, so a missing secret changes nothing.
for file in "$realms_dir"/*.json; do
  with_secrets "$file" > "$work/${file##*/}"
done

# The TOTP of the panel in the realm backoffice (docs/features/admin-totp/spec.md). The login flow of the current shape:
# a change of the shape in the repository gets a new alias (browser-totp-2), which the job builds with the requirement
# of the TOTP form of the pinned older one and pins, so the switch of the panel survives it.
flow=browser-totp
forms="$flow forms"
exempt=totp-exempt
config_alias=totp-unless-exempt
# The roles of the service account of backoffice-api (the user service-account-backoffice-api of the realm file, which
# the chart drops with the other users): the staff accounts, and the requirement of the TOTP form.
service_roles="view-users query-users manage-users manage-realm"
# The shape of the flow: level,index,step,requirement per execution (the step is the provider, or the alias of a
# subflow); the TOTP form without its requirement, which is the switch of the panel, and with the alias of its config.
expected_shape="0,0,auth-cookie,ALTERNATIVE
0,1,$forms,ALTERNATIVE
1,0,auth-username-password-form,REQUIRED
1,1,auth-conditional-otp-form,$config_alias"

kcb() {
  "$kcadm" "$@" -r backoffice
}

# path <alias>: the alias as a segment of a path (the built-in flows have spaces).
path() {
  printf '%s' "$1" | sed 's/ /%20/g'
}

# shape <alias>: prints the shape of the flow; the requirement of its TOTP form goes to $work/otp and the id of the
# config of that form to $work/otp-config (both empty without a TOTP form).
shape() {
  kcb get "authentication/flows/$(path "$1")/executions" \
    --fields level,index,providerId,displayName,requirement,alias,authenticationConfig --format csv --noquotes \
    > "$work/executions"
  : > "$work/otp"
  : > "$work/otp-config"
  while IFS=, read -r level index provider display requirement alias config; do
    case "$provider" in
      auth-conditional-otp-form)
        echo "$level,$index,$provider,$alias"
        printf '%s' "$requirement" > "$work/otp"
        printf '%s' "$config" > "$work/otp-config"
        ;;
      "") echo "$level,$index,$display,$requirement" ;;
      *) echo "$level,$index,$provider,$requirement" ;;
    esac
  done < "$work/executions"
}

# config_ok <id>: the config of a TOTP form skips it for the role totp-exempt only and asks every other account.
config_ok() {
  [ -n "$1" ] || return 1
  kcb get "authentication/config/$1" < /dev/null > "$work/config" || return 1
  grep -q "\"skipOtpRole\" : \"$exempt\"" "$work/config" && grep -q '"defaultOtpOutcome" : "force"' "$work/config" &&
    [ "$(grep -c '^    "' "$work/config")" -eq 2 ]
}

# flow_id <alias>: the id of the top-level flow, empty when there is none.
flow_id() {
  kcb get authentication/flows --fields alias,id --format csv --noquotes < /dev/null | sed -n "s/^$1,//p"
}

# build_flow <requirement>: the flow $flow from nothing, its TOTP form with the requirement.
build_flow() {
  kcb create authentication/flows -s alias="$flow" -s providerId=basic-flow -s topLevel=true -s builtIn=false \
    -s "description=Browser login: an existing SSO session, or a password followed by a one-time code unless the account is exempt"
  kcb create "authentication/flows/$flow/executions/execution" -s provider=auth-cookie
  kcb create "authentication/flows/$flow/executions/flow" -s "alias=$forms" -s type=basic-flow \
    -s "description=Username and password, then a one-time code unless the account has the role $exempt"
  kcb create "authentication/flows/$(path "$forms")/executions/execution" -s provider=auth-username-password-form
  kcb create "authentication/flows/$(path "$forms")/executions/execution" -s provider=auth-conditional-otp-form
  kcb get "authentication/flows/$flow/executions" --fields id,level,index,priority --format csv --noquotes > "$work/built"
  otp=""
  while IFS=, read -r id level index priority; do
    case "$level,$index" in
      0,0 | 0,1) requirement=ALTERNATIVE ;;
      1,0) requirement=REQUIRED ;;
      1,1) requirement="$1" otp="$id" ;;
      *) echo "keycloak-config: the new flow $flow has an unexpected execution $level,$index" >&2; exit 1 ;;
    esac
    # The update sets the priority too (0 when missing), so the one Keycloak gave stays.
    printf '{"id":"%s","requirement":"%s","priority":%s}' "$id" "$requirement" "$priority" \
      | kcb update "authentication/flows/$flow/executions" -f -
  done < "$work/built"
  printf '{"alias":"%s","config":{"skipOtpRole":"%s","defaultOtpOutcome":"force"}}' "$config_alias" "$exempt" \
    | kcb create "authentication/executions/$otp/config" -f -
  echo "keycloak-config: realm backoffice: the flow $flow built, its TOTP form $1"
}

# The service account of the client shop-accounts of the realm shop (its secret is set with the other clients, from the file, on the
# standard input): the user service-account-shop-accounts must exist, which partialImport does not guarantee in an existing realm
# (the client is added without it), and has the one role view-users. A missing user is made by switching the service accounts of the
# client off and on; the role is given by name, so a repeated run changes nothing.
shop_accounts() {
  accounts_id="$("$kcadm" get clients -r shop -q clientId=shop-accounts --fields id --format csv --noquotes)"
  if [ -z "$("$kcadm" get users -r shop -q username=service-account-shop-accounts -q exact=true --fields id --format csv --noquotes)" ]; then
    "$kcadm" update "clients/$accounts_id" -r shop --merge -s serviceAccountsEnabled=false
    "$kcadm" update "clients/$accounts_id" -r shop --merge -s serviceAccountsEnabled=true
  fi
  "$kcadm" add-roles -r shop --uusername service-account-shop-accounts --cclientid realm-management --rolename view-users
  echo "keycloak-config: realm shop: the service account of shop-accounts has view-users"
}

backoffice_totp() {
  roles=""
  for role in $service_roles; do roles="$roles --rolename $role"; done
  # shellcheck disable=SC2086 # one --rolename per role
  kcb add-roles --uusername service-account-backoffice-api --cclientid realm-management $roles
  echo "keycloak-config: realm backoffice: the service account of backoffice-api has $service_roles"

  pinned="$("$kcadm" get realms/backoffice --fields browserFlow --format csv --noquotes)"
  # The requirement of the TOTP form of the pinned older shape of this flow; none for another flow.
  previous=""
  case "$pinned" in
    "$flow") ;;
    browser-totp*)
      shape "$pinned" > /dev/null
      previous="$(cat "$work/otp")"
      ;;
  esac

  if [ -n "$(flow_id "$flow")" ]; then
    found="$(shape "$flow")"
    if [ "$found" != "$expected_shape" ] || ! config_ok "$(cat "$work/otp-config")"; then
      if [ "$pinned" = "$flow" ]; then
        {
          echo "keycloak-config: the pinned login flow $flow of the realm backoffice is not of the shape of the repository;"
          echo "nothing changed. Restore it as infra/k8s/README.md says (7., TOTP of the panel). Expected:"
          echo "$expected_shape"
          echo "found:"
          echo "$found"
        } >&2
        exit 1
      fi
      # Left incomplete by an interrupted run: built again.
      kcb delete "authentication/flows/$(flow_id "$flow")"
      echo "keycloak-config: realm backoffice: the incomplete flow $flow removed"
      build_flow "$( [ "$previous" = DISABLED ] && echo DISABLED || echo REQUIRED )"
    fi
  else
    build_flow "$( [ "$previous" = DISABLED ] && echo DISABLED || echo REQUIRED )"
  fi
  shape "$flow" > /dev/null
  requirement="$(cat "$work/otp")"

  # Only a role given directly exempts an account (T5): totp-exempt in no composite role and in no group, and every TOTP
  # form of the realm with the config of this flow (whether an account must set up TOTP looks at every config).
  kcb get roles --fields name,composite --format csv --noquotes > "$work/roles"
  while IFS=, read -r role composite; do
    [ "$composite" = true ] || continue
    kcb get "roles/$(path "$role")/composites" --fields name --format csv --noquotes < /dev/null > "$work/composites"
    if grep -qx "$exempt" "$work/composites"; then
      echo "keycloak-config: the role $role of the realm backoffice contains $exempt: only an account may have it; nothing pinned" >&2
      exit 1
    fi
  done < "$work/roles"
  kcb get "roles/$exempt/groups" --fields name --format csv --noquotes > "$work/groups"
  if [ -s "$work/groups" ]; then
    echo "keycloak-config: the role $exempt is given to groups of the realm backoffice ($(tr '\n' ' ' < "$work/groups")): only an account may have it; nothing pinned" >&2
    exit 1
  fi
  kcb get authentication/flows --fields alias --format csv --noquotes > "$work/flows"
  while read -r alias; do
    kcb get "authentication/flows/$(path "$alias")/executions" --fields providerId,authenticationConfig --format csv \
      --noquotes < /dev/null > "$work/forms"
    while IFS=, read -r provider config; do
      [ "$provider" = auth-conditional-otp-form ] || continue
      if ! config_ok "$config"; then
        echo "keycloak-config: the flow $alias of the realm backoffice has a TOTP form with another config than $config_alias; nothing pinned" >&2
        exit 1
      fi
    done < "$work/forms"
  done < "$work/flows"

  # Pinning a stricter flow (TOTP required where it was not) ends every session of the realm before and after, so no
  # session made without TOTP outlives it; a failed first logout stops the job before the change.
  if [ "$pinned" != "$flow" ]; then
    if [ "$requirement" = REQUIRED ] && [ "$previous" != REQUIRED ]; then
      kcb create logout-all
      "$kcadm" update realms/backoffice --merge -s "browserFlow=$flow"
      kcb create logout-all
      echo "keycloak-config: realm backoffice: the flow $flow pinned (TOTP $requirement), every session ended"
    else
      "$kcadm" update realms/backoffice --merge -s "browserFlow=$flow"
      echo "keycloak-config: realm backoffice: the flow $flow pinned (TOTP $requirement)"
    fi
  fi
  while read -r alias; do
    case "$alias" in
      "$flow") ;;
      browser-otp | browser-totp*)
        kcb delete "authentication/flows/$(flow_id "$alias")" < /dev/null
        echo "keycloak-config: realm backoffice: the older flow $alias removed"
        ;;
    esac
  done < "$work/flows"

  # The flow alone asks an account without TOTP to set it up, in the login session only; a default action would be
  # saved on every new account and asked even of an exempt one.
  kcb update authentication/required-actions/CONFIGURE_TOTP --merge -s defaultAction=false
  echo "keycloak-config: realm backoffice: the TOTP of the panel is $requirement (the switch of the panel)"
}

# The reset of the password by e-mail must not skip the TOTP of the panel (docs/features/admin-totp/spec.md, T16): the step
# "Send Reset Email" has force-login (the user is not logged in by the link but goes through the login flow of the panel after the
# new password), and the subflow of the built-in flow that resets the one-time code is off. The realm file has both for a new
# realm; an existing one gets them here, on every run.
backoffice_reset() {
  reset_flow=$(path "reset credentials")
  kcb get "authentication/flows/$reset_flow/executions" --fields id,level,providerId,requirement,priority,authenticationConfig \
    --format csv --noquotes > "$work/reset"
  email="" email_config=""
  while IFS=, read -r id level provider requirement priority config; do
    case "$provider" in
      reset-credential-email) email="$id" email_config="$config" ;;
      "")
        [ "$level" = 0 ] && [ "$requirement" != DISABLED ] || continue
        printf '{"id":"%s","requirement":"DISABLED","priority":%s}' "$id" "$priority" \
          | kcb update "authentication/flows/$reset_flow/executions" -f -
        echo "keycloak-config: realm backoffice: the step of reset credentials that resets the one-time code switched off"
        ;;
    esac
  done < "$work/reset"
  if [ -z "$email" ]; then
    echo "keycloak-config: the flow reset credentials of the realm backoffice has no step Send Reset Email; nothing pinned" >&2
    exit 1
  fi
  if [ -z "$email_config" ]; then
    printf '{"alias":"reset-force-login","config":{"force-login":"true"}}' | kcb create "authentication/executions/$email/config" -f -
    echo "keycloak-config: realm backoffice: reset credentials forces the login after the reset"
  elif ! kcb get "authentication/config/$email_config" < /dev/null | grep -q '"force-login" : "true"'; then
    printf '{"id":"%s","alias":"reset-force-login","config":{"force-login":"true"}}' "$email_config" \
      | kcb update "authentication/config/$email_config" -f -
    echo "keycloak-config: realm backoffice: reset credentials forces the login after the reset"
  fi
  kcb update realms/backoffice --merge -s resetPasswordAllowed=true
}

# The test accounts of the panel (T12): the tools log in with them by the password only. They are those of the realm file,
# one backoffice.test-account.<login>.json each (templates/_keycloak.tpl). The group is their marker: its members must be
# some of these logins, and an account with one of these logins must be in it, or nothing changes. A missing one is created
# from its file: in the group, with the e-mail and the name of the realm file (without them Keycloak asks for them after
# the password), enabled as keycloak.testAccountsEnabled says, with the password PANEL_TEST_PASSWORD; an existing one keeps
# its state and its password (make test-accounts switches them during a window of measurement). Every run gives each
# totp-exempt and test-admin the role admin of the superadministrator, which only adds a role the account lacks; the
# other test accounts get their roles of the panel in the database of the shop (backoffice:seed-demo,
# docs/features/staff-rbac/spec.md).
test_group=panel-test-accounts

backoffice_test_accounts() {
  test_accounts=""
  for file in "$work"/backoffice.test-account.*.json; do
    [ -e "$file" ] || continue
    account="${file#"$work/backoffice.test-account."}"
    test_accounts="$test_accounts ${account%.json}"
  done
  group_id="$(kcb get "group-by-path/$test_group" --fields id --format csv --noquotes)"
  kcb get "groups/$group_id/members" --fields username --format csv --noquotes > "$work/members"
  while read -r member; do
    case " $test_accounts " in
      *" $member "*) ;;
      *)
        echo "keycloak-config: the group $test_group of the realm backoffice has the account $member, which is no test account; nothing changed" >&2
        exit 1
        ;;
    esac
  done < "$work/members"
  missing=""
  for account in $test_accounts; do
    grep -qx "$account" "$work/members" && continue
    if [ -n "$(kcb get users -q "username=$account" -q exact=true --fields id --format csv --noquotes)" ]; then
      echo "keycloak-config: the account $account of the realm backoffice is not in the group $test_group, so it is no test account; nothing changed" >&2
      exit 1
    fi
    missing="$missing $account"
  done

  for account in $missing; do
    kcb create users -f - < "$work/backoffice.test-account.$account.json" > /dev/null
    echo "keycloak-config: realm backoffice: the test account $account created"
  done
  for account in $test_accounts; do
    if [ "$account" = test-admin ]; then
      kcb add-roles --uusername "$account" --rolename admin --rolename "$exempt" < /dev/null
    else
      kcb add-roles --uusername "$account" --rolename "$exempt" < /dev/null
    fi
  done
  echo "keycloak-config: realm backoffice: the test accounts have $exempt, test-admin also admin"
}

KC_CLI_PASSWORD="$KC_BOOTSTRAP_ADMIN_PASSWORD" "$kcadm" config credentials --server "$server" --realm master \
  --user "$KC_BOOTSTRAP_ADMIN_USERNAME" >/dev/null

existing="$("$kcadm" get realms --fields realm)"

for realm in shop backoffice; do
  case "$existing" in
    *"\"realm\" : \"$realm\""*)
      "$kcadm" create partialImport -r "$realm" -s ifResourceExists=SKIP -o -f - < "$work/$realm.json" > "$work/import"
      added="$(grep -c '"action" : "ADDED"' "$work/import" || true)"
      skipped="$(grep -c '"action" : "SKIPPED"' "$work/import" || true)"
      echo "keycloak-config: realm $realm exists: $added added, $skipped skipped, nothing overwritten"
      ;;
    *)
      "$kcadm" create realms -f - < "$work/$realm.json"
      echo "keycloak-config: realm $realm created"
      ;;
  esac

  "$kcadm" update "realms/$realm" --merge -f - < "$work/$realm.settings.json"
  clients=""
  for file in "$work/$realm".client.*.json; do
    [ -e "$file" ] || continue
    client="${file#"$work/$realm.client."}"
    client="${client%.json}"
    id="$("$kcadm" get clients -r "$realm" -q "clientId=$client" --fields id --format csv --noquotes)"
    if [ -z "$id" ]; then
      echo "keycloak-config: client $client of the realm $realm is not in Keycloak" >&2
      exit 1
    fi
    "$kcadm" update "clients/$id" -r "$realm" --merge -f - < "$file"
    clients="$clients $client"
  done
  for file in "$work/$realm".localization.*.json; do
    [ -e "$file" ] || continue
    locale="${file#"$work/$realm.localization."}"
    locale="${locale%.json}"
    "$kcadm" create "localization/$locale" -r "$realm" -f - < "$file"
    echo "keycloak-config: realm $realm: the texts $locale set"
  done
  if [ "$realm" = shop ]; then
    "$kcadm" update authentication/required-actions/delete_account -r "$realm" --merge -s enabled=true
    "$kcadm" add-roles -r "$realm" --rname "default-roles-$realm" --cclientid account --rolename delete-account
    echo "keycloak-config: realm $realm: the deletion of the account in the account console is enabled"
    shop_accounts
  fi
  if [ "$realm" = backoffice ]; then
    backoffice_totp
    backoffice_reset
    backoffice_test_accounts
  fi
  echo "keycloak-config: realm $realm: the values of $realm.settings.json set, and those of the clients:${clients:- none}"
done
echo "keycloak-config: done"
