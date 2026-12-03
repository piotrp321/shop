<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use OpenApi\Attributes as OA;

/**
 * An OpenAPI response with problem details (`application/problem+json`), in one line of a controller. The constants
 * are the descriptions shared by many operations, so one edit changes them everywhere.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class ProblemResponse extends OA\Response
{
    public const string INVALID_JSON = 'The body is not valid JSON (problem details).';
    public const string NOT_JSON = 'The body is not JSON (problem details).';
    public const string INVALID_TOKEN = 'Missing or invalid access token (problem details, `WWW-Authenticate: Bearer`).';
    public const string INVALID_STAFF_TOKEN = 'Missing or invalid access token, also one of the `backoffice` realm (problem details, `WWW-Authenticate: Bearer`).';
    public const string INVALID_OPTIONAL_TOKEN = 'An access token was sent and is invalid (problem details, `WWW-Authenticate: Bearer`). No token is needed.';
    public const string ISSUER_UNAVAILABLE = 'The keys of the token issuer cannot be fetched (problem details without detail).';
    public const string OPTIONAL_ISSUER_UNAVAILABLE = 'A token was sent and the keys of its issuer cannot be fetched (problem details without detail).';
    public const string INVALID_QUERY = 'Invalid query parameters or paging cursor (problem details with `violations`).';

    /** @param string $schema the schema of `#/components/schemas` the body follows */
    public function __construct(int $response, string $description, string $schema = 'Problem')
    {
        parent::__construct(
            response: $response,
            description: $description,
            content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/'.$schema)),
        );
    }
}
