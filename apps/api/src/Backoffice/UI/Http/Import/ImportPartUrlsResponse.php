<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

final readonly class ImportPartUrlsResponse
{
    /**
     * @param list<array{number: int, url: string}> $parts
     */
    public function __construct(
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
