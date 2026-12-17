<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The permission of the type of a new export or import, whose type is in the body: decided by #[IsGranted] before the
 * body is read and validated, so a staff member without it gets the 403 whatever the body is ("403 przed walidacją
 * treści", docs/features/csv-transfer/spec.md, U2). The `type` is taken from the JSON as sent: a known type needs its
 * permission; no type, an unknown one or a body that does not parse needs the permission of some type of the kind,
 * and the validation of the body answers then (400, 415, 422 at `type`). The controller checks the validated type again.
 *
 * @extends Voter<string, Request>
 */
final class TransferTypeVoter extends Voter
{
    public const string EXPORT = 'TRANSFER_TYPE_EXPORT';
    public const string IMPORT = 'TRANSFER_TYPE_IMPORT';

    public function __construct(private readonly TransferAccess $access)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (self::EXPORT === $attribute || self::IMPORT === $attribute) && $subject instanceof Request;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        \assert($subject instanceof Request);
        $type = self::typeOf($subject);
        if (self::IMPORT === $attribute) {
            return null !== $type && \in_array($type, $this->access->knownImportTypes(), true)
                ? $this->access->mayImport($type)
                : [] !== $this->access->importTypes();
        }

        return null !== $type && \in_array($type, $this->access->knownTypes(), true)
            ? $this->access->mayExport($type)
            : [] !== $this->access->exportTypes();
    }

    private static function typeOf(Request $request): ?string
    {
        try {
            $body = json_decode($request->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($body) && \is_string($body['type'] ?? null) ? $body['type'] : null;
    }
}
