<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Staff;

use App\Backoffice\Application\Port\LoginPolicy;
use App\Backoffice\Application\Staff\LoginPolicyUnknown;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;

/**
 * The global requirement of TOTP in Keycloak: the requirement (REQUIRED or DISABLED) of the TOTP form of the login flow
 * browser-totp (docs/features/admin-totp/spec.md, T1). The state is known only when the realm pins that flow and the
 * flow has the shape the Job keycloak-config builds (charts/shop/files/scripts/keycloak-config.sh, `expected_shape` and
 * `config_ok`, the same comparison): its steps, their order and requirements, and the config of the TOTP form that
 * skips it for the role totp-exempt only.
 */
final readonly class KeycloakLoginPolicy implements LoginPolicy
{
    public const string FLOW = 'browser-totp';
    private const string OTP_FORM = 'auth-conditional-otp-form';
    private const string CONFIG_ALIAS = 'totp-unless-exempt';
    /** level,index,step,requirement per execution; the TOTP form with the alias of its config instead of its requirement. */
    private const string SHAPE = "0,0,auth-cookie,ALTERNATIVE\n0,1,".self::FLOW." forms,ALTERNATIVE\n1,0,auth-username-password-form,REQUIRED\n1,1,".self::OTP_FORM.','.self::CONFIG_ALIAS;
    private const array CONFIG = ['defaultOtpOutcome' => 'force', 'skipOtpRole' => KeycloakStaffAccounts::EXEMPT_ROLE];
    private const array REQUIREMENTS = ['REQUIRED' => true, 'DISABLED' => false];

    public function __construct(
        private KeycloakRealmApi $api,
    ) {
    }

    public function totpRequired(): bool
    {
        return self::REQUIREMENTS[$this->otpForm()['requirement']];
    }

    public function requireTotp(bool $required): void
    {
        $form = $this->otpForm();
        $form['requirement'] = $required ? 'REQUIRED' : 'DISABLED';
        $this->api->call('PUT', '/authentication/flows/'.self::FLOW.'/executions', ['json' => $form]);
    }

    public function endAllSessions(): void
    {
        $this->api->call('POST', '/logout-all');
    }

    /**
     * The execution of the TOTP form of the pinned flow, checked.
     *
     * @return array<string, mixed>&array{requirement: 'REQUIRED'|'DISABLED'}
     *
     * @throws LoginPolicyUnknown|StaffDirectoryUnavailable
     */
    private function otpForm(): array
    {
        // A 404 is false: of the realm, no pinned flow; of the executions, no such flow.
        [$realm, $executions] = $this->api->readAll([
            $this->api->send('GET', ''),
            $this->api->send('GET', '/authentication/flows/'.self::FLOW.'/executions'),
        ], static fn (): false => false);
        $pinned = \is_array($realm) ? ($realm['browserFlow'] ?? null) : null;
        if (self::FLOW !== $pinned) {
            throw new LoginPolicyUnknown(\sprintf('The realm pins the login flow %s, not %s.', \is_string($pinned) ? $pinned : 'none', self::FLOW));
        }
        false !== $executions || throw new LoginPolicyUnknown('The pinned login flow '.self::FLOW.' does not exist.');
        \is_array($executions) || throw new StaffDirectoryUnavailable('Keycloak gave no executions of the flow.');

        $shape = [];
        $form = null;
        foreach ($executions as $execution) {
            \is_array($execution) || throw new StaffDirectoryUnavailable('Keycloak gave no execution.');
            $step = self::text($execution['providerId'] ?? null) ?? self::text($execution['displayName'] ?? null);
            $level = self::number($execution['level'] ?? null).','.self::number($execution['index'] ?? null);
            if (self::OTP_FORM === $step) {
                $shape[] = $level.','.$step.','.self::text($execution['alias'] ?? null);
                $form = $execution;
            } else {
                $shape[] = $level.','.$step.','.self::text($execution['requirement'] ?? null);
            }
        }
        if (self::SHAPE !== implode("\n", $shape) || null === $form) {
            throw new LoginPolicyUnknown("The pinned login flow is not of the shape of the repository:\n".implode("\n", $shape));
        }
        $requirement = $form['requirement'] ?? null;
        if (!\is_string($requirement) || !isset(self::REQUIREMENTS[$requirement])) {
            throw new LoginPolicyUnknown(\sprintf('The TOTP form of the pinned login flow is %s.', \is_string($requirement) ? $requirement : 'without a requirement'));
        }
        // The shape names the alias of the config, so the form has one.
        $configId = self::text($form['authenticationConfig'] ?? null) ?? throw new LoginPolicyUnknown('The TOTP form of the pinned login flow has no config.');
        $config = $this->api->call('GET', '/authentication/config/'.rawurlencode($configId));
        $config = \is_array($config) && \is_array($config['config'] ?? null) ? $config['config'] : [];
        ksort($config);
        if (self::CONFIG !== $config) {
            throw new LoginPolicyUnknown('The TOTP form of the pinned login flow has another config than '.self::CONFIG_ALIAS.'.');
        }
        $form['requirement'] = $requirement;

        return $form;
    }

    private static function text(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }

    private static function number(mixed $value): string
    {
        return \is_int($value) ? (string) $value : '?';
    }
}
