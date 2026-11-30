<?php

declare(strict_types=1);

namespace App\Tests\Support\Search;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A PSR-18 decorator that makes Elasticsearch fail the way a down, a slow or an overloaded cluster does, without
 * touching the cluster: while a fault is set every request fails with it and never leaves the process; with none it
 * passes the request on. Counts the requests it was asked for, so a test can tell that nothing was asked.
 */
final class FaultingHttpClient implements ClientInterface
{
    public const string REFUSED = 'refused';
    public const string TIMEOUT = 'timeout';
    public const string UNAVAILABLE = 'unavailable';
    public const string REJECTED = 'rejected';
    public const string BAD_REQUEST = 'bad request';

    public int $requests = 0;

    public function __construct(private readonly ClientInterface $inner, public ?string $fault = null)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        ++$this->requests;

        return match ($this->fault) {
            null => $this->inner->sendRequest($request),
            self::REFUSED => throw self::networkError($request, 'Connection refused for "http://elasticsearch:9200/"'),
            self::TIMEOUT => throw self::networkError($request, 'Idle timeout reached for "http://elasticsearch:9200/products/_search"'),
            self::UNAVAILABLE => self::json(503, ['error' => ['type' => 'service_unavailable', 'reason' => 'the cluster is not ready'], 'status' => 503]),
            self::REJECTED => self::json(429, ['error' => ['type' => 'es_rejected_execution_exception', 'reason' => 'the queue is full'], 'status' => 429]),
            self::BAD_REQUEST => self::json(400, ['error' => ['type' => 'search_phase_execution_exception', 'reason' => 'a query the cluster cannot run'], 'status' => 400]),
            default => throw new \LogicException('Unknown fault '.$this->fault),
        };
    }

    /**
     * @param array<mixed> $body
     */
    private static function json(int $status, array $body): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json', 'X-Elastic-Product' => 'Elasticsearch'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private static function networkError(RequestInterface $request, string $message): NetworkExceptionInterface
    {
        return new class($request, $message) extends \RuntimeException implements NetworkExceptionInterface {
            public function __construct(private readonly RequestInterface $request, string $message)
            {
                parent::__construct($message);
            }

            public function getRequest(): RequestInterface
            {
                return $this->request;
            }
        };
    }
}
