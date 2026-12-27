<?php

declare(strict_types=1);

namespace App\Tests\Support\Search;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A PSR-18 decorator for a switch of the alias that Elasticsearch still applies when the client gives up: the request
 * (POST /_aliases) ends with a network error and takes effect before the next deletion of an index, which waits behind
 * it in the queue of the master, or in {@see applySwitch()}.
 */
final class LateAliasSwitchHttpClient implements ClientInterface
{
    private ?RequestInterface $pending = null;

    public function __construct(private readonly ClientInterface $inner)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if ('POST' === $request->getMethod() && '/_aliases' === $request->getUri()->getPath()) {
            $this->pending = $request;

            throw ResponseDroppingHttpClient::networkError($request);
        }
        if ('DELETE' === $request->getMethod()) {
            $this->applySwitch();
        }

        return $this->inner->sendRequest($request);
    }

    public function applySwitch(): void
    {
        $request = $this->pending;
        $this->pending = null;
        if (null !== $request) {
            $this->inner->sendRequest($request);
        }
    }
}
