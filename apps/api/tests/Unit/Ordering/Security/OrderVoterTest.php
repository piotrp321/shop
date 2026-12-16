<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Security;

use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Backoffice\Infrastructure\Security\StaffUser;
use App\Customer\Infrastructure\Security\CustomerUser;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\StaffTransition;
use App\Ordering\Infrastructure\Security\OrderVoter;
use App\Tests\Unit\Ordering\OrderExamples;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A status change of an order is decided for its transition (docs/features/staff-rbac/spec.md, "Wymuszanie w API"):
 * shipping and delivering need orders.fulfil, cancelling orders.cancel, a return orders.return; no other permission,
 * not even all the others together, grants one.
 */
final class OrderVoterTest extends TestCase
{
    private const int GRANTED = VoterInterface::ACCESS_GRANTED;
    private const int DENIED = VoterInterface::ACCESS_DENIED;

    /**
     * @return iterable<string, array{StaffTransition, string}>
     */
    public static function transitions(): iterable
    {
        yield 'ship' => [StaffTransition::Ship, P::ORDERS_FULFIL];
        yield 'deliver' => [StaffTransition::Deliver, P::ORDERS_FULFIL];
        yield 'cancel' => [StaffTransition::Cancel, P::ORDERS_CANCEL];
        yield 'return' => [StaffTransition::Return, P::ORDERS_RETURN];
    }

    #[DataProvider('transitions')]
    public function testATransitionNeedsItsPermissionAndNoOther(StaffTransition $transition, string $permission): void
    {
        $everyOther = array_values(array_diff(P::all(), [$permission]));

        self::assertSame(self::GRANTED, $this->vote($this->staff([$permission]), $transition));
        self::assertSame(self::DENIED, $this->vote($this->staff($everyOther), $transition));
    }

    /**
     * docs/features/order-edit/spec.md, E3: the correction of the details needs orders.edit and an order whose
     * details may change (new or paid, with its personal data).
     */
    public function testACorrectionOfTheDetailsNeedsOrdersEditAndAChangeableOrder(): void
    {
        $now = new \DateTimeImmutable(OrderExamples::PLACED_AT);
        $changeable = BackofficeOrderView::of(OrderExamples::placed(), $now);
        $anonymized = BackofficeOrderView::of(OrderExamples::placed(anonymized: true), $now);
        $everyOther = array_values(array_diff(P::all(), [P::ORDERS_EDIT]));

        self::assertSame(self::GRANTED, $this->voteOn($this->staff([P::ORDERS_EDIT]), $changeable, OrderVoter::EDIT_ORDER_DETAILS));
        self::assertSame(self::DENIED, $this->voteOn($this->staff($everyOther), $changeable, OrderVoter::EDIT_ORDER_DETAILS));
        self::assertSame(self::DENIED, $this->voteOn($this->staff([P::ORDERS_EDIT]), $anonymized, OrderVoter::EDIT_ORDER_DETAILS));
        self::assertSame(self::DENIED, $this->voteOn(new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'anna', true, []), $anonymized, OrderVoter::EDIT_ORDER_DETAILS));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voteOn($this->staff([P::ORDERS_EDIT]), StaffTransition::Ship, OrderVoter::EDIT_ORDER_DETAILS));
    }

    public function testTheSuperadministratorMakesEveryTransition(): void
    {
        foreach (StaffTransition::cases() as $transition) {
            self::assertSame(self::GRANTED, $this->vote(new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'anna', true, []), $transition));
        }
    }

    public function testACustomerAndAnAnonymousTokenAreDenied(): void
    {
        self::assertSame(self::DENIED, $this->vote(new CustomerUser('58276b79-2248-4817-8b28-5dbbb4f343ab', 'jan@example.com', 'Jan'), StaffTransition::Cancel));
        self::assertSame(self::DENIED, new OrderVoter()->vote(new NullToken(), StaffTransition::Cancel, [OrderVoter::CHANGE_ORDER_STATUS]));
    }

    public function testAbstainsWithoutATransitionAndOnOtherAttributes(): void
    {
        $admin = new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'anna', true, []);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($admin, null));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($admin, 'cancel'));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, new OrderVoter()->vote(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()), StaffTransition::Cancel, [P::ORDERS_CANCEL]));
    }

    /**
     * @param list<string> $permissions
     */
    private function staff(array $permissions): StaffUser
    {
        return new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'anna', false, $permissions);
    }

    private function vote(UserInterface $user, mixed $subject): int
    {
        return $this->voteOn($user, $subject, OrderVoter::CHANGE_ORDER_STATUS);
    }

    private function voteOn(UserInterface $user, mixed $subject, string $attribute): int
    {
        return new OrderVoter()->vote(new UsernamePasswordToken($user, 'admin', $user->getRoles()), $subject, [$attribute]);
    }
}
