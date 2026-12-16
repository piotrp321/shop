<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The text rules of POST and PUT /api/v1/admin/products that the contract of texts (TextContractTest, CatalogTextRows)
 * does not reach: a lone surrogate escape in the JSON body and a name of only Unicode whitespace.
 */
final class ProductTextRulesEndpointsTest extends WebTestCase
{
    use Factories;
    use ProductAdminEndpointTestTrait;

    private const string PRODUCTS = '/api/v1/admin/products';
    private const string PLACEHOLDER = 'TEXT_UNDER_TEST';

    /**
     * @return array<string, mixed> the changes of a valid body that put the text in the field
     */
    private function changesWith(string $field, string $text): array
    {
        return match ($field) {
            'name' => ['name' => $text],
            'shortDescription' => ['shortDescription' => $text],
            'alt' => ['images' => [['key' => $this->originalKey(), 'alt' => $text]]],
            'axis' => ['variantAxes' => [$text]],
            'value' => ['variants' => [['variantId' => null, 'values' => [$text], 'sku' => '', 'ean' => ''], ['variantId' => null, 'values' => ['L'], 'sku' => '', 'ean' => '']]],
            default => throw new \LogicException(\sprintf('Unknown field %s.', $field)),
        };
    }

    /**
     * Sends the write as the given method: POST creates, PUT edits a product created first.
     *
     * @param array<string, mixed> $changes
     */
    private function write(string $method, array $changes, ?string $rawInstead = null): void
    {
        $path = self::PRODUCTS;
        $body = $this->body($changes);
        if ('PUT' === $method) {
            $view = $this->createProduct();
            $path .= '/'.self::string($view['id']);
            $body = $this->editBody($view, $changes);
        }
        $json = json_encode($body, \JSON_THROW_ON_ERROR);
        if (null !== $rawInstead) {
            $json = str_replace(self::PLACEHOLDER, $rawInstead, $json);
        }
        $this->client->request($method, $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['admin']),
            'HTTP_IDEMPOTENCY_KEY' => Uuid::v4()->toRfc4122(),
        ], content: $json);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidUtf8(): iterable
    {
        foreach (['POST', 'PUT'] as $method) {
            yield "$method name with a lone low surrogate" => [$method, 'name', 'a\udc80b'];
            yield "$method name with a lone high surrogate" => [$method, 'name', 'a\ud800b'];
        }
    }

    /**
     * Invalid UTF-8 never reaches the validator of a write: the JSON decoder refuses a body with a malformed byte or a
     * lone surrogate escape first, so the answer is 400 and nothing is saved or changed. The rule for such a text in
     * the validator and in the value objects is covered by ProductWriteValidationTest and TextTest.
     */
    #[DataProvider('invalidUtf8')]
    public function testInvalidUtf8CannotBeDeliveredToAFieldAndIsABadRequestNotAServerError(string $method, string $field, string $json): void
    {
        $this->write($method, $this->changesWith($field, self::PLACEHOLDER), $json);

        $this->assertProblem(400);
        self::assertSame('PUT' === $method ? 1 : 0, $this->connection->fetchOne('SELECT COUNT(*) FROM catalog_product'));
        if ('PUT' === $method) {
            self::assertSame(1, $this->connection->fetchOne('SELECT version FROM catalog_product'));
        }
    }

    public function testAProductNameOfOnlyUnicodeWhitespaceIsAViolationOfTheName(): void
    {
        $this->write('POST', ['name' => "\u{00A0}\u{00A0}"]);

        self::assertSame([['propertyPath' => 'name', 'title' => 'Podaj nazwę produktu.']], $this->violations());
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM catalog_product'));
    }
}
