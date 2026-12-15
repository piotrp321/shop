<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\SystemSection;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The state of the system, with `system.status.view`.', required: ['release', 'services', 'queues', 'messages'])]
final readonly class SystemStatusResponse
{
    /**
     * @param list<DashboardServiceResponse>    $services
     * @param list<DashboardQueueResponse>|null $queues
     */
    public function __construct(
        #[OA\Property(description: 'The revision the application was built from (the release of Sentry); null when the build did not set it.', example: '0123456789abcdef0123456789abcdef01234567', nullable: true)]
        public ?string $release,
        #[OA\Property(
            description: 'Always in this order: postgres, redis, elasticsearch, rabbitmq, keycloak, garage, imgproxy, mailpit. A service that does not answer within 1 s is down.',
            type: 'array',
            items: new OA\Items(ref: new Model(type: DashboardServiceResponse::class)),
        )]
        public array $services,
        #[OA\Property(
            description: 'Queues of the broker. Null when its management API does not answer.',
            type: 'array',
            items: new OA\Items(ref: new Model(type: DashboardQueueResponse::class)),
            nullable: true,
        )]
        public ?array $queues,
        #[OA\Property(ref: new Model(type: DashboardMessagesResponse::class))]
        public DashboardMessagesResponse $messages,
    ) {
    }

    public static function of(SystemSection $system, ?string $release): self
    {
        return new self(
            $release,
            array_map(DashboardServiceResponse::of(...), $system->services),
            null === $system->queues ? null : array_map(DashboardQueueResponse::of(...), $system->queues),
            DashboardMessagesResponse::of($system->messages),
        );
    }
}
