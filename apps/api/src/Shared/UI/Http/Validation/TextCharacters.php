<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * The text has no character the rule of texts forbids (App\Shared\Domain\Text, T1), looked for in the value as it came:
 * the trim of the other constraints of the field would drop some of them at the ends. `allowed` lists the characters
 * a field takes besides the rule (e.g. the line breaks of a stock note). A value that is not a string, or not valid
 * UTF-8, is left to the other constraints of the field (Length names the charset).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class TextCharacters extends Constraint
{
    public function __construct(public string $message, public string $allowed = '', ?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }
}
