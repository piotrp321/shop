<?php

declare(strict_types=1);

namespace App\Tests\Support\Contract;

use Osteel\OpenApi\Testing\ValidatorBuilder;
use Osteel\OpenApi\Testing\ValidatorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The OpenAPI documents as the contract of the API in the tests (docs/features/api-contract/spec.md): every answer of
 * a route under /api/v1 that a test receives is validated against the document of the route (status, headers, body).
 * Requests are not validated: tests send non-canonical input on purpose (spaces around an e-mail address, repeated
 * query keys the validator reads as one value), and the inputs have their own guards (tests/Functional/Shared/InputContract).
 * The operations that got a validated successful answer are remembered for ContractCoverageExtension. State of the
 * PHPUnit process: the validators are built once per document.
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
        try {
            $validator->validate($response, $template, $method);
        } catch (\Throwable $e) {
            throw new ContractViolation(\sprintf('%s %s (%d) breaks %s: %s', $method, $request->getRequestUri(), $response->getStatusCode(), $document, $e->getMessage()), $e);
        }
        if ($response->getStatusCode() < 400) {
            self::$covered[$document][$method.' '.$template] = true;
        }
    }

    /** @return array<string, true> "METHOD /path" of every operation of the document */
    public static function operations(string $document): array
    {
        if (!isset(self::$operations[$document])) {
            $spec = json_decode((string) file_get_contents(self::path($document)), true, flags: \JSON_THROW_ON_ERROR);
            \assert(\is_array($spec) && \is_array($spec['paths']));
            $operations = [];
            foreach ($spec['paths'] as $path => $item) {
                \assert(\is_array($item));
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
