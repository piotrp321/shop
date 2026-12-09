<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Staff\StaffAccount;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A staff account of the panel with the state of its two-step login (TOTP).')]
final readonly class StaffAccountResponse
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        #[OA\Property(description: 'Account id (the `sub` of its tokens).', format: 'uuid', example: 'f05dcc92-3f9f-41ba-a905-5325ece4a239')]
        public string $id,
        #[OA\Property(example: 'jan.nowak')]
        public string $username,
        #[OA\Property(nullable: true, example: 'Jan')]
        public ?string $firstName,
        #[OA\Property(nullable: true, example: 'Nowak')]
        public ?string $lastName,
        #[OA\Property(nullable: true, example: 'jan.nowak@example.com')]
        public ?string $email,
        #[OA\Property(description: 'The account may log in.')]
        public bool $enabled,
        #[OA\Property(
            description: 'Staff roles, without any other realm role; empty for an account without access to the panel.',
            type: 'array',
            items: new OA\Items(type: 'string', enum: ['admin', 'support', 'warehouse', 'marketing']),
            example: ['support'],
        )]
        public array $roles,
        #[OA\Property(description: 'The account has a TOTP credential (an authenticator application).')]
        public bool $totpConfigured,
        #[OA\Property(description: 'The account is exempt from TOTP: it logs in with its password only, also when TOTP is required.')]
        public bool $totpExempt,
        #[OA\Property(description: 'A test account of the panel (the tests, the load tests and the measurements log in with it).')]
        public bool $testAccount,
    ) {
    }

    public static function of(StaffAccount $account): self
    {
        return new self(
            $account->id,
            $account->username,
            $account->firstName,
            $account->lastName,
            $account->email,
            $account->enabled,
            $account->staffRoles,
            $account->totpConfigured,
            $account->totpExempt,
            $account->testAccount,
        );
    }
}
