<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Port\BillingRules;
use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Query\BillingDetailsView;
use App\Invoicing\Domain\BillingProfileRepository;
use App\Invoicing\Domain\InvalidBillingProfile;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The details by the rules of the checkout (BillingRules), written with the current moment, so an order placed before
 * the change and processed after it does not undo it.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeBillingDetailsHandler
{
    public function __construct(private BillingRules $rules, private BillingProfileRepository $profiles, private Clock $clock)
    {
    }

    /**
     * @throws InvalidBillingProfile
     */
    public function __invoke(ChangeBillingDetails $command): BillingDetailsView
    {
        $profile = $this->rules->profileOf($command->type, $command->name, $command->nip, $command->street, $command->postalCode, $command->city);
        $this->profiles->remember($command->customerId, $profile, $this->clock->now());

        // The stored set: a concurrent write of a later moment wins over this one, so the answer is not the request.
        return BillingDetailsView::of($this->profiles->find($command->customerId) ?? $profile);
    }
}
