<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

use App\Delivery\Domain\DeliveryMethodId;
use App\Delivery\Domain\DeliveryMethodRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportDeliveryMethodsHandler
{
    public function __construct(private DeliveryMethodRepository $methods)
    {
    }

    /**
     * The methods by id, a key that does not change while the export runs, so a revised method is exported once (E4); only
     * those created at or before the start of the job. One method more than the limit is read to tell the end.
     *
     * @throws \InvalidArgumentException when the cursor is not one of a page of this export
     */
    public function __invoke(ExportDeliveryMethods $query): DeliveryMethodExportPage
    {
        $methods = $this->methods->createdUntil($query->startedAt, self::after($query->cursor), $query->limit + 1);
        $ended = \count($methods) <= $query->limit;
        $methods = \array_slice($methods, 0, $query->limit);
        $last = array_last($methods);

        return new DeliveryMethodExportPage(
            array_map(DeliveryMethodView::of(...), $methods),
            null === $last ? ($query->cursor ?? []) : ['after' => $last->id()->toString()],
            $ended,
        );
    }

    /**
     * @param array<string, mixed>|null $cursor
     */
    private static function after(?array $cursor): ?DeliveryMethodId
    {
        if (null === $cursor || [] === $cursor) {
            return null;
        }
        $after = $cursor['after'] ?? null;

        return \is_string($after) ? DeliveryMethodId::fromString($after) : throw new \InvalidArgumentException('The cursor is not one of a page of the export of the delivery methods.');
    }
}
