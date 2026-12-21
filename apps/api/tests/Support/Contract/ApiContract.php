<?php

declare(strict_types=1);

namespace App\Tests\Support\Contract;

use Osteel\OpenApi\Testing\ValidatorBuilder;
use Osteel\OpenApi\Testing\ValidatorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The OpenAPI documents as the contract of the API in the tests (docs/features/api-contract/spec.md): every answer of
 * a route under /api/v1 that a test receives is validated against the document of the route (status, headers, body),
 * and so is the request of every successful answer, with the repeated keys of the query string read as the document
 * describes them (`brand=a&brand=b`), not as PHP parses them. A test that sends on purpose input the API accepts but
 * the document does not describe (white space the API trims, an Authorization header with a tab) says so with
 * acceptNonCanonicalInput() for the rest of the test. The operations that got a validated successful answer are
 * remembered for ContractCoverageExtension. State of the PHPUnit process: the documents and validators are read once.
 */
final class ApiContract
{
    public const string STORE = 'openapi.json';
    public const string ADMIN = 'openapi-admin.json';

    /** @var array<string, ValidatorInterface> */
    private static array $validators = [];

    /** @var array<string, array<string, true>> per document, "METHOD /path" of every operation */
    private static array $operations = [];

    /** @var array<string, array<string, true>> per document, "METHOD /path" of the operations with a validated success */
    private static array $covered = [];

    /** @var array<string, array<string, mixed>> */
    private static array $documents = [];

    private static ?string $nonCanonicalInput = null;

    /**
     * The current test sends input the API accepts but the document does not describe; its successful requests are not
     * validated until the test ends (ContractCoverageExtension calls endTest()). The answers still are.
     */
    public static function acceptNonCanonicalInput(string $reason): void
    {
        \assert('' !== trim($reason));
        self::$nonCanonicalInput = $reason;
    }

    public static function endTest(): void
    {
        self::$nonCanonicalInput = null;
    }

    /**
     * The document of the path of a route, null for a route outside the contract (the payment simulator, /health, the
     * routes tests/Support adds under /api/v1/_test).
     */
    public static function documentOf(string $template): ?string
    {
        if (1 === preg_match('#^/api/v1/(admin(/|$)|_test/)#', $template)) {
            return str_starts_with($template, '/api/v1/admin') ? self::ADMIN : null;
        }

        return 1 === preg_match('#^/api/v1(/|$)#', $template) ? self::STORE : null;
    }

    /**
     * @param string $template the path of the route, as in the document (`/api/v1/products/{slug}`)
     *
     * @throws ContractViolation
     */
    public static function check(string $template, Request $request, Response $response): void
    {
        $document = self::documentOf($template);
        $method = strtoupper($request->getMethod());
        // An unexpected server error is a failure of the test anyway; it is no operation of any document.
        if (null === $document || Response::HTTP_INTERNAL_SERVER_ERROR === $response->getStatusCode()) {
            return;
        }
        // The router also matches the path with a trailing slash; the document describes the path of the route only.
        if (str_ends_with($request->getPathInfo(), '/') && !str_ends_with($template, '/')) {
            return;
        }
        $operations = self::operations($document);
        if ('HEAD' === $method && !isset($operations['HEAD '.$template])) {
            return;
        }
        if (!isset($operations[$method.' '.$template])) {
            throw new ContractViolation(\sprintf('%s %s is not an operation of %s.', $method, $template, $document));
        }

        $validator = self::$validators[$document] ??= ValidatorBuilder::fromJsonFile(self::path($document))->getValidator();
        $status = $response->getStatusCode();
        try {
            $validator->validate($response, $template, $method);
        } catch (\Throwable $e) {
            throw new ContractViolation(\sprintf('%s %s (%d) breaks %s: %s', $method, $request->getRequestUri(), $status, $document, $e->getMessage()), $e);
        }
        if ($status >= 400) {
            return;
        }
        // A request the document forbids that the API accepts: the document is stricter than the API.
        // The validator wants a body whenever the operation has a requestBody, also an optional one that is left out.
        if (null === self::$nonCanonicalInput && !self::omitsOptionalBody($request, $document, $template, $method)) {
            try {
                $validator->validate(self::withDocumentedQuery($request, self::parameters($document, $template, $method)), $template, $method);
            } catch (\Throwable $e) {
                throw new ContractViolation(\sprintf('%s %s (%d) succeeded with a request %s does not allow (a test that sends such input on purpose calls ApiContract::acceptNonCanonicalInput()): %s', $method, $request->getRequestUri(), $status, $document, $e->getMessage()), $e);
            }
        }
        self::$covered[$document][$method.' '.$template] = true;
    }

    /** The request has no body and the document does not require one (`requestBody` without `required: true`). */
    private static function omitsOptionalBody(Request $request, string $document, string $template, string $method): bool
    {
        $operation = self::map(self::map(self::map(self::document($document)['paths'] ?? null)[$template] ?? null)[strtolower($method)] ?? null);
        $body = self::map($operation['requestBody'] ?? null);

        return '' === $request->getContent() && [] !== $body && true !== ($body['required'] ?? false);
    }

    /**
     * The request with the query parameters read from the raw query string: a parameter of type array gets every value
     * of its key, another parameter the last one, like PHP and the API; a request with files is multipart/form-data.
     *
     * @param array<string, array<string, mixed>> $parameters the query parameters of the operation by name
     */
    public static function withDocumentedQuery(Request $request, array $parameters): Request
    {
        $values = [];
        foreach (explode('&', $request->server->getString('QUERY_STRING')) as $pair) {
            if ('' === $pair) {
                continue;
            }
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            $values[urldecode($key)][] = urldecode($value);
        }
        $query = [];
        foreach ($values as $key => $list) {
            $type = self::map($parameters[$key]['schema'] ?? null)['type'] ?? null;
            $query[$key] = 'array' === $type ? $list : $list[array_key_last($list)];
        }

        $request = $request->duplicate($query);
        // The test client sends files without the Content-Type header a browser sets.
        if (0 !== $request->files->count() && !str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data')) {
            $request->headers->set('Content-Type', 'multipart/form-data');
        }

        return $request;
    }

    /**
     * @return array<string, array<string, mixed>> the query parameters of the operation by name
     */
    public static function parameters(string $document, string $template, string $method): array
    {
        $operation = self::map(self::map(self::map(self::document($document)['paths'] ?? null)[$template] ?? null)[strtolower($method)] ?? null);
        $parameters = [];
        foreach (self::map($operation['parameters'] ?? null) as $parameter) {
            $parameter = self::map($parameter);
            if ('query' === ($parameter['in'] ?? null) && \is_string($parameter['name'] ?? null)) {
                $parameters[$parameter['name']] = $parameter;
            }
        }

        return $parameters;
    }

    /**
     * @return array<string, mixed> the decoded document
     */
    public static function document(string $document): array
    {
        if (!isset(self::$documents[$document])) {
            $spec = json_decode((string) file_get_contents(self::path($document)), true, flags: \JSON_THROW_ON_ERROR);
            self::$documents[$document] = self::map($spec);
        }

        return self::$documents[$document];
    }

    /**
     * A JSON object or list of a decoded document as an array, any other value as an empty one.
     *
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    /** @return array<string, true> "METHOD /path" of every operation of the document */
    public static function operations(string $document): array
    {
        if (!isset(self::$operations[$document])) {
            $operations = [];
            foreach (self::map(self::document($document)['paths'] ?? null) as $path => $item) {
                $item = self::map($item);
                foreach (array_keys($item) as $method) {
                    if (\in_array($method, ['get', 'put', 'post', 'delete', 'patch', 'head', 'options'], true)) {
                        $operations[strtoupper($method).' '.$path] = true;
                    }
                }
            }
            self::$operations[$document] = $operations;
        }

        return self::$operations[$document];
    }

    /** @return list<string> "METHOD /path" of the operations of the document without a validated success yet */
    public static function uncovered(string $document): array
    {
        return array_keys(array_diff_key(self::operations($document), self::$covered[$document] ?? []));
    }

    public static function path(string $document): string
    {
        return \dirname(__DIR__, 3).'/'.$document;
    }
}
