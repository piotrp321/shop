<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Command\CategoryReindexRun;
use App\Catalog\Application\Port\CategoryReindexRuns;
use App\Catalog\Domain\Category\CategoryId;

/**
 * Runs in memory; records the calls in order ("start", "lock", "find", "advance", "close", "settle", "finish").
 */
final class InMemoryCategoryReindexRuns implements CategoryReindexRuns
{
    /** @var array<string, CategoryReindexRun> */
    public array $runs = [];
    /** @var array<string, \DateTimeImmutable> */
    public array $finishedAt = [];
    /** @var array<string, array<int, true>> the batches counted, by run */
    public array $settled = [];
    /** @var list<string> */
    public array $calls = [];
    private int $next = 0;

    public function start(CategoryId $categoryId): string
    {
        $this->calls[] = 'start';
        $id = \sprintf('00000000-0000-4000-8000-%012d', ++$this->next);
        $this->runs[$id] = new CategoryReindexRun($id, $categoryId->toString(), null, 0, false);

        return $id;
    }

    public function startPriceRefresh(CategoryId $categoryId): string
    {
        $this->calls[] = 'start';
        $id = \sprintf('00000000-0000-4000-8000-%012d', ++$this->next);
        $this->runs[$id] = new CategoryReindexRun($id, $categoryId->toString(), null, 0, false, null, true);

        return $id;
    }

    public function startForParameter(string $parameterKey): string
    {
        $this->calls[] = 'start';
        $id = \sprintf('00000000-0000-4000-8000-%012d', ++$this->next);
        $this->runs[$id] = new CategoryReindexRun($id, null, null, 0, false, $parameterKey);

        return $id;
    }

    public function lock(string $runId): ?CategoryReindexRun
    {
        $this->calls[] = 'lock';

        return $this->runs[$runId] ?? null;
    }

    public function find(string $runId): ?CategoryReindexRun
    {
        $this->calls[] = 'find';

        return $this->runs[$runId] ?? null;
    }

    public function advance(string $runId, string $cursor, int $nextBatch): void
    {
        $this->calls[] = 'advance';
        $run = $this->runs[$runId];
        $this->runs[$runId] = new CategoryReindexRun($run->id, $run->categoryId, $cursor, $nextBatch, false, $run->parameterKey, $run->priceRefresh, $run->totalBatches, $run->doneBatches);
    }

    public function closeBatches(string $runId, int $total): void
    {
        $this->calls[] = 'close';
        $run = $this->runs[$runId];
        $this->runs[$runId] = new CategoryReindexRun($run->id, $run->categoryId, $run->cursor, $run->nextBatch, $run->finished, $run->parameterKey, $run->priceRefresh, $total, $run->doneBatches);
    }

    public function settleBatch(string $runId, int $batch): bool
    {
        $this->calls[] = 'settle';
        if (isset($this->settled[$runId][$batch])) {
            return false;
        }
        $this->settled[$runId][$batch] = true;
        $run = $this->runs[$runId];
        $this->runs[$runId] = new CategoryReindexRun($run->id, $run->categoryId, $run->cursor, $run->nextBatch, $run->finished, $run->parameterKey, $run->priceRefresh, $run->totalBatches, $run->doneBatches + 1);

        return true;
    }

    public function finish(string $runId, \DateTimeImmutable $at): void
    {
        $this->calls[] = 'finish';
        $run = $this->runs[$runId];
        $this->runs[$runId] = new CategoryReindexRun($run->id, $run->categoryId, $run->cursor, $run->nextBatch, true, $run->parameterKey, $run->priceRefresh, $run->totalBatches, $run->doneBatches);
        $this->finishedAt[$runId] = $at;
    }
}
