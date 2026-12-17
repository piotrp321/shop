<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The innermost decorator of the transport of every HTTP client in the tests (config/services.yaml): it passes the
 * requests through and keeps the method and the limits of each, unless a test asked with failNext() that the next
 * requests of a method end with the transport error of a stalled peer, before anything reaches the network.
 */
final class FaultyHttpTransport implements HttpClientInterface, ResetInterface
{
    /** @var array{failures: array<string, int>, sent: list<array{method: string, url: string, timeout: ?float, max_duration: ?float}>} */
    private array $state = ['failures' => [], 'sent' => []];

    public function __construct(private readonly HttpClientInterface $inner)
    {
    }

    public function failNext(string $method, int $times = 1): void
    {
        $this->state['failures'][$method] = $times;
    }

    /**
     * @return list<array{method: string, url: string, timeout: ?float, max_duration: ?float}>
     */
    public function sent(): array
    {
        return $this->state['sent'];
    }

    public function reset(): void
    {
        $this->state['failures'] = [];
        $this->state['sent'] = [];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->state['sent'][] = [
            'method' => $method,
            'url' => $url,
            'timeout' => is_numeric($options['timeout'] ?? null) ? (float) $options['timeout'] : null,
            'max_duration' => is_numeric($options['max_duration'] ?? null) ? (float) $options['max_duration'] : null,
        ];

        if (($this->state['failures'][$method] ?? 0) > 0) {
            --$this->state['failures'][$method];

            return MockResponse::fromRequest($method, $url, $options, new MockResponse('', [
                'error' => \sprintf('Idle timeout reached for "%s".', $url),
            ]));
        }

        return $this->inner->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        // A response of failNext() is a MockResponse, which only MockResponse::stream() reads.
        $mocks = [];
        $real = [];
        foreach ($responses instanceof ResponseInterface ? [$responses] : $responses as $response) {
            if ($response instanceof MockResponse) {
                $mocks[] = $response;
            } else {
                $real[] = $response;
            }
        }

        if ([] === $mocks) {
            return $this->inner->stream($real, $timeout);
        }
        if ([] === $real) {
            return new ResponseStream(MockResponse::stream($mocks, $timeout));
        }

        throw new \LogicException('The faulty transport does not stream its failures together with real responses.');
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        $clone = new self($this->inner->withOptions($options));
        $clone->state = &$this->state;

        return $clone;
    }
}
