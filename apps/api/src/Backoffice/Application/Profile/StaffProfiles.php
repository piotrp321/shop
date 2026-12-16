<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Profile;

/**
 * The profiles of the staff members, by the `sub` of their token. A member without a row has the default avatar.
 */
interface StaffProfiles
{
    public function avatarKey(string $staffId): ?string;

    /**
     * The avatar keys of the members, in one query.
     *
     * @param list<string> $staffIds
     *
     * @return array<string, string> staff id => key, only for the members with an avatar
     */
    public function avatarKeys(array $staffIds): array;

    /** null brings back the default avatar. */
    public function setAvatar(string $staffId, ?string $avatarKey, \DateTimeImmutable $now): void;
}
