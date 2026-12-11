<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

use App\Delivery\Application\Port\PickupPoints;
use App\Shared\Domain\Text;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class PickupPointsHandler
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private PickupPoints $points)
    {
    }

    /**
     * @return list<PickupPointView>
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function search(SearchPickupPoints $query): array
    {
        $prefix = Text::normalize($query->query);
        $length = mb_strlen($prefix);
        if ($length < SearchPickupPoints::MIN_LENGTH || $length > SearchPickupPoints::MAX_LENGTH || Text::hasForbiddenCharacters($query->query)) {
            return [];
        }

        return $this->points->search($prefix, SearchPickupPoints::LIMIT);
    }

    #[AsMessageHandler(bus: 'query.bus')]
    public function get(GetPickupPoint $query): ?PickupPointView
    {
        $id = strtolower($query->id);

        return 1 === preg_match(self::UUID, $id) ? $this->points->get($id) : null;
    }
}
