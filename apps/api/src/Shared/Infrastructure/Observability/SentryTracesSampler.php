<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Observability;

use Sentry\Tracing\SamplingContext;

/**
 * The `traces_sampler` of Sentry (config/packages/sentry.yaml): every transaction of the API is sampled at the configured
 * rate, whatever the caller sent in `sentry-trace` (docs/features/identity-hardening/spec.md, D11). Without it the SDK
 * keeps the decision of the parent, so any client could make its requests traced and use up the quota of the project.
 */
final readonly class SentryTracesSampler
{
    public function __construct(private float $rate)
    {
    }

    public function __invoke(SamplingContext $context): float
    {
        return $this->rate;
    }
}
