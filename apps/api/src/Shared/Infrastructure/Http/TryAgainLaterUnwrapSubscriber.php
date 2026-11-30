<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Domain\Exception\TryAgainLater;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A {@see TryAgainLater} thrown by a handler of the sync bus reaches the kernel wrapped in a HandlerFailedException. The
 * framework picks the log level of an exception (`framework.exceptions`: `info` for TryAgainLater, spec
 * docs/features/overload-protection/spec.md, R2) from the exception of the event, without unwrapping it, so this puts the
 * one wrapped TryAgainLater in its place before the framework logs it (priority 0). The response is the same:
 * ProblemDetailsSubscriber and ServerErrorReporter unwrap the bus failure themselves.
 */
final readonly class TryAgainLaterUnwrapSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onException', 1]];
    }

    public function onException(ExceptionEvent $event): void
    {
        $exception = ExceptionStatus::unwrapHandlerFailure($event->getThrowable());
        if ($exception instanceof TryAgainLater && $exception !== $event->getThrowable()) {
            $event->setThrowable($exception);
        }
    }
}
