<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/products/{id}/search-status. The violation messages never contain the submitted value.
 */
final readonly class ProductSearchStatusQuery
{
    public const string BAD_VERSION = 'Wersja produktu musi być dodatnią liczbą całkowitą.';

    public function __construct(
        // Anything the query string can carry (`version[]=1` too): checked by validateVersion, so every wrong value gets the same message.
        #[OA\Property(type: 'integer', minimum: 1, example: 3)]
        public mixed $version = null,
    ) {
    }

    #[Assert\Callback]
    public function validateVersion(ExecutionContextInterface $context): void
    {
        if (!\is_string($this->version) || 1 !== preg_match('/^[1-9][0-9]{0,18}$/D', $this->version) || (string) (int) $this->version !== $this->version) {
            $context->buildViolation(self::BAD_VERSION)->atPath('version')->addViolation();
        }
    }

    /**
     * The version the validation has accepted.
     */
    public function version(): int
    {
        return \is_string($this->version) ? (int) $this->version : throw new \LogicException('The version was not validated.');
    }
}
