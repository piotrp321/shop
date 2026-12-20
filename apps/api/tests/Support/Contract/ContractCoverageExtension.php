<?php

declare(strict_types=1);

namespace App\Tests\Support\Contract;

use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\Finished as TestFinished;
use PHPUnit\Event\Test\FinishedSubscriber as TestFinishedSubscriber;
use PHPUnit\Event\TestSuite\Finished;
use PHPUnit\Event\TestSuite\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The guard of operations without a contract test: when the whole `functional` suite has run (no filter, no group),
 * every operation of both OpenAPI documents must have had a successful answer validated by ApiContract. A missing one
 * is a PHPUnit warning, which fails the run (docs/features/api-contract/spec.md). After every test it ends the
 * acceptance of non-canonical input of ApiContract.
 */
final class ContractCoverageExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class implements TestFinishedSubscriber {
            public function notify(TestFinished $event): void
            {
                ApiContract::endTest();
            }
        });

        if ($configuration->hasFilter() || $configuration->hasExcludeFilter() || $configuration->hasGroups()
            || $configuration->hasExcludeGroups() || $configuration->hasTestsCovering() || $configuration->hasTestsUsing()
            || $configuration->hasTestIdFilter() || $configuration->hasTestIdFilterFile()) {
            return;
        }

        $facade->registerSubscriber(new class implements FinishedSubscriber {
            public function notify(Finished $event): void
            {
                if ('functional' !== $event->testSuite()->name()) {
                    return;
                }
                $missing = [];
                foreach ([ApiContract::STORE, ApiContract::ADMIN] as $document) {
                    foreach (ApiContract::uncovered($document) as $operation) {
                        $missing[] = $document.': '.$operation;
                    }
                }
                if ([] !== $missing) {
                    EventFacade::emitter()->testRunnerTriggeredPhpunitWarning(
                        "Operations of the OpenAPI documents without a functional test that gets a successful answer:\n".implode("\n", $missing),
                    );
                }
            }
        });
    }
}
