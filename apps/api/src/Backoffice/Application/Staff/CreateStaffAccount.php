<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;
use Symfony\Component\Uid\Uuid;

/**
 * Creates a staff account with an invitation and gives it roles and direct permissions
 * (docs/features/staff-admin/spec.md, "Zakładanie konta"). The id of the account follows from the actor and the
 * Idempotency-Key, so a retry of the same request finds the account it created and nobody else can compute it.
 */
final readonly class CreateStaffAccount
{
    private const string NAMESPACE = '9b1e5c4a-3f0d-5a6e-8c2b-7d4f1e0a9c63';

    public string $id;

    /**
     * @param list<string> $roleIds
     * @param list<string> $permissions a closed set
     */
    public function __construct(
        public AccessActor $actor,
        public string $idempotencyKey,
        public string $username,
        public string $firstName,
        public string $lastName,
        public string $email,
        public array $roleIds,
        public array $permissions,
    ) {
        $this->id = Uuid::v5(Uuid::fromString(self::NAMESPACE), $actor->id."\n".$idempotencyKey)->toRfc4122();
    }

    /**
     * The request without the differences a retry may have (the case of the username and the address, the order and
     * the repetitions of the roles and permissions): one key with another fingerprint is another request.
     */
    public function fingerprint(): string
    {
        $roleIds = array_values(array_unique($this->roleIds));
        sort($roleIds);
        $permissions = array_values(array_unique($this->permissions));
        sort($permissions);

        return hash('sha256', json_encode(
            [mb_strtolower($this->username), $this->firstName, $this->lastName, mb_strtolower($this->email), $roleIds, $permissions],
            \JSON_THROW_ON_ERROR,
        ));
    }

    public function account(): NewStaffAccount
    {
        return new NewStaffAccount($this->id, $this->username, $this->firstName, $this->lastName, $this->email);
    }
}
