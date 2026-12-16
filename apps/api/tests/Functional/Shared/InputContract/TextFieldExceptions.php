<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

/**
 * The texts of the body that stay outside the rule of texts, each with the reason (spec:
 * docs/features/api-input-contract/spec.md, "Pola tekstowe poza regułą"): the list of exceptions of the guard of the
 * closed list of text fields (ClosedTextFieldList). A new text of the body or a new phrase `q` gets a row of the table
 * of the contract of texts (TextRows), or an entry here with the reason. The query parameters other than `q` (`path`,
 * `option`, `chunk`, `after`, `customerId`, `discountCode` of the cart) are not texts of the body: the guard of the
 * closed list of the inputs (ClosedInputList) has them. A body that is an object of any members is named `.*` (the
 * webhooks of the payment providers), a body that is a list of any members `[]`.
 */
final class TextFieldExceptions
{
    /**
     * @return list<array{field: string, operations: list<string>, reason: string}> the field as the documents name it
     *                                                                              (`images[].key`, `.*` for a body
     *                                                                              that is an object of any members), the operations
     *                                                                              ("METHOD /path") and the reason
     */
    public static function all(): array
    {
        $categories = ['POST /api/v1/admin/categories', 'PUT /api/v1/admin/categories/{id}'];
        $products = ['POST /api/v1/admin/products', 'PUT /api/v1/admin/products/{id}'];
        $deliveryMethods = ['POST /api/v1/admin/delivery-methods', 'PUT /api/v1/admin/delivery-methods/{id}'];
        $banners = ['POST /api/v1/admin/content/banners', 'PUT /api/v1/admin/content/banners/{id}'];
        $closed = 'a closed alphabet or a closed list of values, no text typed by people';

        return [
            ['field' => 'slug', 'operations' => $categories, 'reason' => $closed],
            ['field' => 'taxClass', 'operations' => $products, 'reason' => $closed],
            ['field' => 'images[].key', 'operations' => $products, 'reason' => $closed],
            ['field' => 'variants[].sku', 'operations' => $products, 'reason' => 'a closed alphabet (A-Z, 0-9 and - _ . /) with its own trimming and capitals; T1 on the value as it came, then T2, then the format (docs/features/product-data/spec.md)'],
            ['field' => 'variants[].ean', 'operations' => $products, 'reason' => 'a format of digits with the check digit of GS1 and its own trimming; T1 on the value as it came, then T2, then the format (docs/features/product-data/spec.md)'],
            ['field' => 'code', 'operations' => ['POST /api/v1/admin/products'], 'reason' => 'the closed alphabet of the SKU (A-Z, 0-9 and - _ . /) with its own trimming and capitals; T1 on the value as it came, then T2, then the format (docs/features/csv-transfer/spec.md, K1)'],
            ['field' => 'code', 'operations' => ['POST /api/v1/admin/discount-codes'], 'reason' => 'a format with its own trimming (docs/features/discount-codes/spec.md)'],
            ['field' => 'code', 'operations' => ['POST /api/v1/admin/warehouses'], 'reason' => $closed],
            ['field' => 'trackingNumber', 'operations' => ['POST /api/v1/admin/orders/{orderId}/status-changes', 'PUT /api/v1/admin/orders/{orderId}/tracking-number'], 'reason' => 'a format with its own trimming (docs/features/order-management/spec.md)'],
            ['field' => 'trackingUrlTemplate', 'operations' => $deliveryMethods, 'reason' => 'a format with its own trimming (docs/features/delivery/spec.md)'],
            ['field' => 'imageKey', 'operations' => $banners, 'reason' => 'the key of an original in the image storage, a closed format checked by the rule of the image keys and by its existence (docs/features/content/spec.md)'],
            ['field' => 'linkPath', 'operations' => $banners, 'reason' => 'an internal path of the store, a format with its own rule: one leading `/`, no scheme, host, white space or backslash (docs/features/content/spec.md)'],
            ['field' => 'discountCode', 'operations' => ['POST /api/v1/orders', 'POST /api/v1/me/orders'], 'reason' => 'a text empty by T3 places the order without a code and a wrong code is the rejection of the code, not an error of the input'],
            ['field' => 'query q', 'operations' => ['GET /api/v1/admin/return-requests'], 'reason' => 'a closed format, never a fragment: the whole number of an order or of a request; T1 on the value as it came, then T2, then the format (docs/features/post-sale/spec.md)'],
            ['field' => 'query q', 'operations' => ['GET /api/v1/admin/invoices'], 'reason' => 'a closed format, never a fragment: the whole number of a document, of an order or a NIP; T1 on the value as it came, then T2, then the format (docs/features/invoicing/spec.md, F14)'],
            ['field' => 'permissions[]', 'operations' => ['POST /api/v1/admin/roles', 'PUT /api/v1/admin/roles/{id}', 'PUT /api/v1/admin/staff/{id}/access', 'POST /api/v1/admin/staff'], 'reason' => $closed.' (the keys of the catalog of permissions; an unknown one, a non-text or a missing required permission is a 422 at `permissions`)'],
            ['field' => 'username', 'operations' => ['POST /api/v1/admin/staff'], 'reason' => 'a closed alphabet (A-Z, a-z, 0-9 and . _ -, 3 to 50 characters, a letter or a digit first), stored in lower case, never changed (docs/features/staff-admin/spec.md)'],
            ['field' => 'type', 'operations' => ['POST /api/v1/admin/exports'], 'reason' => $closed.' (the registry of the export types; an unknown one is a 422 at `type`)'],
            ['field' => 'filters.*', 'operations' => ['POST /api/v1/admin/exports'], 'reason' => 'the list query parameters of the grid, each checked by the rules and the messages of the grid\'s list (its phrase `q` by the rule of texts, docs/features/csv-transfer/spec.md, E1); an unknown name or a value that is not a text is a 422 at `filters.<name>`'],
            ['field' => 'type', 'operations' => ['POST /api/v1/admin/imports'], 'reason' => $closed.' (the registry of the import types; an unknown one is a 422 at `type`)'],
            ['field' => 'parts[].sha256', 'operations' => ['POST /api/v1/admin/imports/{id}/parts'], 'reason' => 'a format: 44 characters of base64 of a SHA-256, signed into the address of the part (docs/features/csv-transfer/spec.md, I1)'],
            ['field' => 'parts[].etag', 'operations' => ['POST /api/v1/admin/imports/{id}/complete'], 'reason' => 'the ETag the storage gave the part, compared by the storage when the upload is completed: a wrong one is a 422 of the parts, no text typed by people'],
            ['field' => '.*', 'operations' => ['POST /api/v1/payments/webhooks/{provider}'], 'reason' => 'the body of a payment provider, in the format of the provider and verified by its signature before it is read: the adapter takes only identifiers, a status or a type, a currency code, an amount and a time from it, each strictly typed, and no text typed by people (docs/features/payment/spec.md)'],
        ];
    }
}
