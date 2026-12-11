<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Delivery\Application\Query\SearchPickupPoints;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/pickup-points. The messages never contain the submitted value.
 */
final class PickupPointsQuery
{
    #[Assert\Sequentially([
        new Assert\NotBlank(message: 'Wpisz miejscowość albo kod pocztowy.', normalizer: [Text::class, 'normalize']),
        new TextCharacters(message: 'Wyszukiwana fraza zawiera niedozwolone znaki.'),
        new Assert\Length(min: SearchPickupPoints::MIN_LENGTH, max: SearchPickupPoints::MAX_LENGTH, minMessage: 'Wpisz co najmniej 2 znaki.', maxMessage: 'Wyszukiwana fraza może mieć najwyżej 60 znaków.', normalizer: [Text::class, 'normalize']),
    ])]
    public string $query = '';
}
