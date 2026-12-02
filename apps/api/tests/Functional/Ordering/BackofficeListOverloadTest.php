<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use App\Tests\Functional\Shared\Sentry\SentryEnvironment;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The expensive lists of the panel (docs/features/overload-protection/spec.md, R4): the order list and the customer list
 * with a search phrase run their queries in one of the panel places of the pod. Without a free place the list is refused
 * at once with a 503, `Retry-After` and a Polish `detail`, never stored and not a Sentry event; the lists without a
 * phrase have no limit.
 */
final class BackofficeListOverloadTest extends WebTestCase
{
    use SentryEnvironment;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->enableSentry();
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function searches(): iterable
    {
        yield 'orders, a fragment' => ['/api/v1/admin/orders?q=kowal'];
        yield 'orders, a number' => ['/api/v1/admin/orders?q=R-100001'];
        yield 'orders, an email' => ['/api/v1/admin/orders?q=jan@example.com'];
        yield 'orders, a fragment with a status and days' => ['/api/v1/admin/orders?q=kowal&status=paid&placedFrom=2026-11-01'];
        yield 'customers, a fragment' => ['/api/v1/admin/customers?q=kowal'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listsWithoutAPhrase(): iterable
    {
        yield 'orders' => ['/api/v1/admin/orders'];
        yield 'orders with a status and days' => ['/api/v1/admin/orders?status=paid&placedFrom=2026-11-01'];
        yield 'pending refunds' => ['/api/v1/admin/orders?refund=pending'];
        yield 'customers' => ['/api/v1/admin/customers'];
        yield 'customers by the paid amount' => ['/api/v1/admin/customers?sort=-paidGross'];
    }

    #[DataProvider('searches')]
    public function testWithoutAFreePanelPlaceASearchIsRefusedAtOnceWithRetryAfterAndNoEvent(string $path): void
    {
        $this->holdingEveryPlace(fn () => $this->get($path));

        self::assertResponseStatusCodeSame(503);
        $response = $this->client->getResponse();
        self::assertSame('5', $response->headers->get('Retry-After'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $problem = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame('Lista jest chwilowo przeciążona. Spróbuj ponownie za chwilę.', $problem['detail'] ?? null);
        self::assertSame([], self::sentry($this->client->getContainer())->envelopes());
    }

    #[DataProvider('searches')]
    public function testWithAFreePlaceASearchAnswers(string $path): void
    {
        $this->get($path);

        self::assertResponseIsSuccessful();
    }

    #[DataProvider('listsWithoutAPhrase')]
    public function testAListWithoutAPhraseHasNoLimit(string $path): void
    {
        $this->holdingEveryPlace(fn () => $this->get($path));

        self::assertResponseIsSuccessful();
    }

    public function testThePlacesAreFreedAfterARefusal(): void
    {
        $this->holdingEveryPlace(fn () => $this->get('/api/v1/admin/orders?q=kowal'));
        self::assertResponseStatusCodeSame(503);

        $this->get('/api/v1/admin/orders?q=kowal');

        self::assertResponseIsSuccessful();
    }

    private function get(string $path): void
    {
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['admin'], ['preferred_username' => 'anna'])]);
    }

    private function holdingEveryPlace(\Closure $work): void
    {
        $slots = self::getContainer()->get('app.panel.execution_slots');
        \assert($slots instanceof ExecutionSlots);
        $count = self::getContainer()->getParameter('app.panel.query_slots');
        \assert(\is_int($count));
        self::assertGreaterThan(0, $count);

        $this->holding($slots, $count, $work);
    }

    private function holding(ExecutionSlots $slots, int $places, \Closure $work): void
    {
        if (0 === $places) {
            $work();

            return;
        }
        $slots->run(function () use ($slots, $places, $work): void {
            $this->holding($slots, $places - 1, $work);
        });
    }
}
