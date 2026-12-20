<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Http;

use App\Tests\Support\Contract\ApiContract;
use App\Tests\Support\Contract\ContractViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The contract check of the functional tests catches an answer the document does not describe
 * (docs/features/api-contract/spec.md).
 */
final class ApiContractTest extends TestCase
{
    private const string PROVIDERS = '/api/v1/payment-providers';

    public function testADescribedAnswerPasses(): void
    {
        $this->expectNotToPerformAssertions();

        ApiContract::check(self::PROVIDERS, Request::create(self::PROVIDERS), new JsonResponse([['code' => 'demo-card', 'name' => 'Karta (demo)']]));
    }

    /**
     * @return iterable<string, array{Response, string}>
     */
    public static function brokenAnswers(): iterable
    {
        yield 'a field the document does not describe' => [new JsonResponse([['code' => 'demo-card', 'name' => 'Karta', 'fee' => 0]]), 'additional properties'];
        yield 'a missing required field' => [new JsonResponse([['code' => 'demo-card']]), 'name'];
        yield 'a status the operation does not have' => [new JsonResponse(['type' => 'about:blank', 'title' => 'Conflict', 'status' => 409], 409), '409'];
    }

    #[DataProvider('brokenAnswers')]
    public function testAnAnswerOutsideTheDocumentFails(Response $response, string $reason): void
    {
        $this->expectException(ContractViolation::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($reason, '/').'/');

        ApiContract::check(self::PROVIDERS, Request::create(self::PROVIDERS), $response);
    }

    public function testARouteWithoutAnOperationFails(): void
    {
        $this->expectException(ContractViolation::class);
        $this->expectExceptionMessage('DELETE /api/v1/payment-providers is not an operation of openapi.json.');

        ApiContract::check(self::PROVIDERS, Request::create(self::PROVIDERS, 'DELETE'), new Response(null, 204));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function paths(): iterable
    {
        yield 'store' => ['/api/v1/products/{slug}', ApiContract::STORE];
        yield 'admin' => ['/api/v1/admin/orders', ApiContract::ADMIN];
        yield 'admin root' => ['/api/v1/admin', ApiContract::ADMIN];
        yield 'similar prefix' => ['/api/v1/administrators', ApiContract::STORE];
        yield 'test route' => ['/api/v1/_test/security/voter', null];
        yield 'outside /api/v1' => ['/health', null];
    }

    #[DataProvider('paths')]
    public function testTheDocumentOfARoute(string $template, ?string $document): void
    {
        self::assertSame($document, ApiContract::documentOf($template));
    }
}
