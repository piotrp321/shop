<?php

declare(strict_types=1);

namespace App\DemoTraffic;

use App\Shared\Domain\Exception\ProblemException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * One action of the simulator in isolation (docs/features/demo-traffic/spec.md, W7): its failure is counted and does
 * not stop the run. A refusal of a rule of the shop (stock gone, total changed, a staff member was first) is a result
 * of the traffic; any other failure goes to the log as an error, so Sentry reports it. The entity manager starts every
 * action empty, and one closed by an error of the database is replaced.
 */
final readonly class Attempts
{
    public function __construct(
        private ManagerRegistry $doctrine,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param callable(): mixed $action
     */
    public function run(Tally $tally, string $kind, callable $action): bool
    {
        try {
            $action();
            $tally->add($kind, 'done');

            return true;
        } catch (Skipped $skipped) {
            $tally->refuse($kind, $skipped->getMessage());

            return false;
        } catch (ProblemException $refused) {
            $tally->refuse($kind, new \ReflectionClass($refused)->getShortName());
            $this->logger->info('Demo traffic: {kind} refused: {reason}', ['kind' => $kind, 'reason' => $refused::class]);

            return false;
        } catch (\Throwable $error) {
            $tally->add($kind, 'failed');
            $this->logger->error('Demo traffic: {kind} failed', ['kind' => $kind, 'exception' => $error]);

            return false;
        } finally {
            $manager = $this->doctrine->getManager();
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
                $this->doctrine->resetManager();
            } else {
                $manager->clear();
            }
        }
    }
}
