<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Domain\Product\ProductParameter;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/filterable-parameters. Strict types; the name follows the rule of the names of the
 * parameters of a product (ProductParameter), and has no colon: the store sends a filter as `<name>:<value>`.
 */
#[OA\Schema(description: 'A parameter to put on the list of filterable parameters.', required: ['name'])]
final readonly class FilterableParameterRequest
{
    public const string NAME = 'Nazwa parametru musi mieć od 1 do 60 znaków, bez znaków sterujących i dwukropka.';
    public const string NAME_TYPE = 'Nazwa parametru musi być tekstem.';

    public function __construct(
        #[OA\Property(type: 'string', description: 'The name of a parameter of products: 1 to 60 characters once trimmed of white space and invisible characters at the ends, without control characters, line separators or a colon. Compared with the names of the parameters without regard to case.', maxLength: ProductParameter::MAX_NAME_LENGTH, example: 'Materiał')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::NAME),
            new Assert\Type('string', message: self::NAME_TYPE),
        ])]
        public mixed $name,
    ) {
    }

    #[Assert\Callback]
    public function validateName(ExecutionContextInterface $context): void
    {
        if (!\is_string($this->name)) {
            return;
        }
        try {
            ProductParameter::of($this->name, '-');
        } catch (\InvalidArgumentException) {
            $context->buildViolation(self::NAME)->atPath('name')->addViolation();

            return;
        }
        if (str_contains($this->name, ':')) {
            $context->buildViolation(self::NAME)->atPath('name')->addViolation();
        }
    }
}
