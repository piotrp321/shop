<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Functional\Shared\Sentry\SentryEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * With traces on, a console command is one transaction, except the commands excluded in config/packages/sentry.yaml
 * (spec: docs/features/sentry/spec.md, P4): the demo traffic and the workers. Each command here is a stand-in with the
 * name of the real one, which it replaces in the application, so nothing of the demo traffic runs; the last one shows that the
 * test sees a transaction when there is one. The worker names its receivers, as the application requires
 * (DisableBulkFailedRetryListener disables it otherwise).
 */
final class SentryConsoleTracingTest extends KernelTestCase
{
    use SentryEnvironment;

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function commands(): iterable
    {
        yield 'the demo traffic' => ['demo-traffic:run', 0];
        yield 'a worker' => ['messenger:consume', 0];
        yield 'another command' => ['test:sentry-traced', 1];
    }

    #[DataProvider('commands')]
    public function testACommandIsOneTransactionUnlessItIsExcluded(string $name, int $transactions): void
    {
        $this->enableSentry(['SENTRY_TRACES_SAMPLE_RATE' => '1.0']);
        $application = new Application(self::bootKernel());
        $application->setAutoExit(false);
        $application->addCommand((new Command($name))
            ->addArgument('receivers', InputArgument::IS_ARRAY)
            ->setCode(static fn (): int => Command::SUCCESS));

        $exitCode = $application->run(new ArrayInput(['command' => $name, 'receivers' => ['async']]), new BufferedOutput());

        self::assertSame(0, $exitCode);
        $sent = self::sentry(self::getContainer())->items('transaction');
        self::assertCount($transactions, $sent);
        if (1 === $transactions) {
            self::assertSame($name, $sent[0]['transaction'] ?? null);
        }
    }
}
