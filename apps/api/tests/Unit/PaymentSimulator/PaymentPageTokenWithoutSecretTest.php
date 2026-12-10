<?php

declare(strict_types=1);

namespace App\Tests\Unit\PaymentSimulator;

use App\PaymentSimulator\Http\PaymentPageController;
use App\PaymentSimulator\Provider;
use App\PaymentSimulator\ProviderCredentials;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Without a webhook secret the CSRF token of the payment page is an HMAC with an empty key, which anyone can compute
 * (#444): no decision is taken, also with exactly that token.
 */
final class PaymentPageTokenWithoutSecretTest extends TestCase
{
    public function testADecisionWithTheTokenOfAnEmptySecretIsRefusedAndNothingIsDispatched(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = new PaymentPageController(self::createStub(EntityManagerInterface::class), $bus, new ProviderCredentials('', 'card-secret'), self::createStub(ClockInterface::class));
        $transactionId = 'tx_0001';
        $request = Request::create('/payment-simulator/demo-transfer/pay/'.$transactionId, 'POST', ['_token' => hash_hmac('sha256', $transactionId, ''), 'decision' => 'pay']);

        $response = $controller->decide($request, Provider::DemoTransfer->value, $transactionId);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }
}
