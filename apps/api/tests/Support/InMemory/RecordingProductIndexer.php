<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Catalog\Application\Port\ProductIndexer;
use App\Catalog\Application\Search\IndexOutcome;
use App\Catalog\Application\Search\ProductDocument;

/**
 * Spy for ProductIndexer: records every document and answers with the queued outcomes (Indexed when none is queued).
 * A queued Throwable is thrown instead; indexMany() takes an answer for every document and throws the first Throwable
 * among them after recording all.
 */
final class RecordingProductIndexer implements ProductIndexer
{
    /** @var list<ProductDocument> */
    public array $indexed = [];

    /** @var list<list<string>> the ids of every call, in order (index() is a call with one id) */
    public array $writes = [];

    /** @var list<IndexOutcome|\Throwable> */
    private array $answers = [];

    public function willReturn(IndexOutcome|\Throwable ...$answers): void
    {
        $this->answers = array_values($answers);
    }

    public function index(ProductDocument $document): IndexOutcome
    {
        return $this->indexMany([$document])[0];
    }

    public function indexMany(array $documents): array
    {
        $this->writes[] = array_map(static fn (ProductDocument $document): string => $document->id, $documents);
        $outcomes = [];
        $failure = null;
        foreach ($documents as $document) {
            $this->indexed[] = $document;
            $answer = array_shift($this->answers) ?? IndexOutcome::Indexed;
            if ($answer instanceof \Throwable) {
                $failure ??= $answer;
            } else {
                $outcomes[] = $answer;
            }
        }

        return null === $failure ? $outcomes : throw $failure;
    }

    public function countDocuments(): int
    {
        return \count($this->indexed);
    }
}
