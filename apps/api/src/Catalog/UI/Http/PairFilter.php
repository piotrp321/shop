<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\RepeatedQueryKey;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A repeated key of GET /api/v1/products whose entries are `<name>:<value>`, split on the first colon: `option` (variant
 * options, {@see options()}) and `parameter` (product parameters, {@see parameters()}). Each kind has its own limits
 * and messages; the violation messages never contain the submitted value.
 */
final readonly class PairFilter
{
    public const string OPTION = 'option';
    public const string PARAMETER = 'parameter';
    public const int MAX_ENTRIES = 50;
    public const int MAX_NAMES = 5;

    private const array RULES = [
        self::OPTION => [
            'nameLength' => 30,
            'valueLength' => 40,
            'bracket' => 'Podaj opcje jako powtórzony klucz option, nie option[].',
            'tooMany' => 'Można podać najwyżej 50 opcji.',
            'encoding' => 'Opcja zawiera niedozwolone znaki.',
            'form' => 'Opcja musi mieć postać oś:wartość.',
            'length' => 'Oś opcji ma od 1 do 30 znaków, a wartość od 1 do 40.',
            'names' => 'Można podać opcje najwyżej 5 różnych osi.',
        ],
        self::PARAMETER => [
            'nameLength' => 60,
            'valueLength' => 200,
            'bracket' => 'Podaj parametry jako powtórzony klucz parameter, nie parameter[].',
            'tooMany' => 'Można podać najwyżej 50 parametrów.',
            'encoding' => 'Parametr zawiera niedozwolone znaki.',
            'form' => 'Parametr musi mieć postać nazwa:wartość.',
            'length' => 'Nazwa parametru ma od 1 do 60 znaków, a wartość od 1 do 200.',
            'names' => 'Można podać parametry najwyżej 5 różnych nazw.',
        ],
    ];

    private function __construct(private string $key, private RepeatedQueryKey $entries)
    {
    }

    /**
     * Wanted variant options, `<axis>:<value>`.
     */
    public static function options(string $queryString): self
    {
        return new self(self::OPTION, RepeatedQueryKey::read($queryString, self::OPTION, self::MAX_ENTRIES));
    }

    /**
     * Wanted product parameters, `<name>:<value>` (a parameter name containing a colon cannot be named, so it is not
     * offered in the facets either).
     */
    public static function parameters(string $queryString): self
    {
        return new self(self::PARAMETER, RepeatedQueryKey::read($queryString, self::PARAMETER, self::MAX_ENTRIES));
    }

    /**
     * @return list<string>
     */
    public function entries(): array
    {
        return $this->entries->values;
    }

    /**
     * The values of each name in the order sent, without repeats. Only meaningful for a valid filter.
     *
     * @return array<int|string, list<string>> keyed by name (PHP turns a numeric name into an int key)
     */
    public function pairs(): array
    {
        $pairs = [];
        foreach ($this->entries->values as $entry) {
            [$name, $value] = explode(':', $entry, 2) + [1 => ''];
            if (!\in_array($value, $pairs[$name] ?? [], true)) {
                $pairs[$name][] = $value;
            }
        }

        return $pairs;
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        $rules = self::RULES[$this->key];
        if ($this->entries->bracketForm) {
            $context->buildViolation($rules['bracket'])->atPath($this->key)->addViolation();
        }
        if (\count($this->entries->values) > self::MAX_ENTRIES) {
            $context->buildViolation($rules['tooMany'])->atPath($this->key)->addViolation();

            return;
        }
        foreach ($this->entries->values as $entry) {
            if (!mb_check_encoding($entry, 'UTF-8') || Text::hasForbiddenCharacters($entry)) {
                $context->buildViolation($rules['encoding'])->atPath($this->key)->addViolation();

                return;
            }
            if (!str_contains($entry, ':')) {
                $context->buildViolation($rules['form'])->atPath($this->key)->addViolation();

                return;
            }
            [$name, $value] = explode(':', $entry, 2);
            if (self::lengthOutside($name, $rules['nameLength']) || self::lengthOutside($value, $rules['valueLength'])) {
                $context->buildViolation($rules['length'])->atPath($this->key)->addViolation();

                return;
            }
        }
        if (\count($this->pairs()) > self::MAX_NAMES) {
            $context->buildViolation($rules['names'])->atPath($this->key)->addViolation();
        }
    }

    /**
     * Nothing but white space counts as empty (no product has such a name or value).
     */
    private static function lengthOutside(string $text, int $max): bool
    {
        return Text::length($text) < 1 || mb_strlen($text) > $max;
    }
}
