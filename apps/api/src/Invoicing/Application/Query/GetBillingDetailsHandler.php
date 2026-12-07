<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

use App\Invoicing\Domain\BillingProfileRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetBillingDetailsHandler
{
    public function __construct(private BillingProfileRepository $profiles)
    {
    }

    /**
     * @throws BillingDetailsNotFound the customer has none
     */
    public function __invoke(GetBillingDetails $query): BillingDetailsView
    {
        $profile = $this->profiles->find($query->customerId) ?? throw new BillingDetailsNotFound();

        return BillingDetailsView::of($profile);
    }
}
