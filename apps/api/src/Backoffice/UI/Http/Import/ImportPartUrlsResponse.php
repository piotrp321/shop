<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'Signed addresses of parts of the file.', required: ['parts'])]
final readonly class ImportPartUrlsResponse
{
    /**
     * @param list<array{number: int, url: string}> $parts
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(type: 'object', required: ['number', 'url'], properties: [
            new OA\Property(property: 'number', type: 'integer'),
            new OA\Property(property: 'url', type: 'string', format: 'uri', description: 'A PUT address of the part valid for 60 seconds; send the `x-amz-checksum-sha256` header with the sum given for it.'),
        ]))]
        public array $parts,
    ) {
    }

    /**
     * @param array<int, string> $urls number => address
     */
    public static function of(array $urls): self
    {
        $parts = [];
        foreach ($urls as $number => $url) {
            $parts[] = ['number' => $number, 'url' => $url];
        }

        return new self($parts);
    }
}
