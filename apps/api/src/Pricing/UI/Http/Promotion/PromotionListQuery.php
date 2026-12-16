<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Pricing\Application\Query\ListPromotions;
use App\Pricing\Domain\Promotion\Promotion;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/admin/promotions. The violation messages never contain the submitted value.
 */
final class PromotionListQuery
{
    /** The values of PromotionStatus. */
    public const array STATUSES = ['planned', 'active', 'ended'];
    /** The values of the type of a promotion. */
    public const array TYPES = ['catalog', 'cart'];
    private const string PHRASE_MESSAGE = 'Fraza musi mieć od 1 do 100 znaków.';
    /** Longer than any cursor the API hands out (a moment and a UUID in JSON and base64url). */
    public const int MAX_CURSOR_LENGTH = 2048;
    /** Also the message of a cursor nobody issued (ListPromotionsController). */
    public const string CURSOR_MESSAGE = 'Kursor stronicowania jest nieprawidłowy.';

    public function __construct(
        #[Assert\Choice(choices: self::STATUSES, message: 'Status promocji musi być jednym z: planned, active, ended.')]
        public readonly ?string $status = null,
        #[Assert\Choice(choices: self::TYPES, message: 'Rodzaj promocji musi być jednym z: catalog, cart.')]
        public readonly ?string $type = null,
        // The rule of texts (Text): the characters of the phrase as it came, then the length of the trimmed phrase.
        #[TextCharacters(message: self::PHRASE_MESSAGE)]
        #[Assert\Length(min: 1, max: Promotion::MAX_NAME_LENGTH, minMessage: self::PHRASE_MESSAGE, maxMessage: self::PHRASE_MESSAGE, charsetMessage: self::PHRASE_MESSAGE, normalizer: [Text::class, 'normalize'])]
        public readonly ?string $q = null,
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH, minMessage: self::CURSOR_MESSAGE, maxMessage: self::CURSOR_MESSAGE, charsetMessage: self::CURSOR_MESSAGE)]
        public readonly ?string $after = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: ListPromotions::MAX_PER_PAGE, notInRangeMessage: 'Liczba promocji na stronie musi być od {{ min }} do {{ max }}.')]
    public int $perPage = ListPromotions::DEFAULT_PER_PAGE;

    /**
     * The part of a name the list is filtered by: `q` trimmed by the rule of texts.
     */
    public function namePart(): ?string
    {
        return null === $this->q ? null : Text::normalize($this->q);
    }
}
