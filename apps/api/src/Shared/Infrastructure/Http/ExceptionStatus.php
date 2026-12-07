<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\InvalidInput;
use App\Shared\Domain\Exception\NotFound;
use App\Shared\Domain\Exception\ProblemException;
use App\Shared\Domain\Exception\TooManyRequests;
use App\Shared\Domain\Exception\Unavailable;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The HTTP status of an exception: the one mapping of the API, used by ProblemDetailsSubscriber for the problem
 * document and by the Sentry reporting of server errors (spec: docs/features/sentry/spec.md, D5). First match wins:
 * - a validation failure (also as the `previous` of an HTTP exception): 400, or 422 when the HTTP exception that wraps
 *   it is a 422 (a request payload),
 * - {@see ProblemException}: status by kind (see PROBLEM_STATUSES), a ProblemException of no known kind is invalid
 *   input; it wins over an HttpExceptionInterface of the same class,
 * - AuthenticationException 401, AccessDeniedException 403 (thrown outside a firewall),
 * - framework HTTP exceptions: their status,
 * - a statement of the database that its time limit cancelled (SQLSTATE 57014), also as the `previous` of another
 *   exception: 503, the client can try again later,
 * - anything else: 500.
 *
 * A dispatch on a bus throws the exception of the failing handler (`unwrap_exceptions`); a Messenger
 * HandlerFailedException that still arrives wraps several exceptions and is a 500.
 */
final class ExceptionStatus
{
    /**
     * Kind of project exception to HTTP status, first match wins.
     */
    private const array PROBLEM_STATUSES = [
        NotFound::class => Response::HTTP_NOT_FOUND,
        Conflict::class => Response::HTTP_CONFLICT,
        InvalidInput::class => Response::HTTP_UNPROCESSABLE_ENTITY,
        TooManyRequests::class => Response::HTTP_TOO_MANY_REQUESTS,
        Unavailable::class => Response::HTTP_SERVICE_UNAVAILABLE,
    ];

    private const string QUERY_CANCELED = '57014';

    private function __construct()
    {
    }

    public static function of(\Throwable $exception): int
    {
        return match (true) {
            null !== self::validationFailure($exception) => self::validationStatus($exception),
            $exception instanceof ProblemException => self::problemStatus($exception),
            $exception instanceof AuthenticationException => Response::HTTP_UNAUTHORIZED,
            $exception instanceof AccessDeniedException => Response::HTTP_FORBIDDEN,
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            self::isCancelledStatement($exception) => Response::HTTP_SERVICE_UNAVAILABLE,
            default => Response::HTTP_INTERNAL_SERVER_ERROR,
        };
    }

    /**
     * Whether the exception, or one of its `previous` chain, is the cancellation of a statement by the time limit of
     * the database (`query_canceled`, 57014: statement_timeout).
     */
    public static function isCancelledStatement(\Throwable $exception): bool
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof DriverException && self::QUERY_CANCELED === $current->getSQLState()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The validation failure the exception is or carries in its `previous` chain; never one inside a
     * HandlerFailedException, which wraps several exceptions of handlers and is a 500.
     */
    public static function validationFailure(\Throwable $exception): ?ValidationFailedException
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof HandlerFailedException) {
                return null;
            }
            if ($current instanceof ValidationFailedException) {
                return $current;
            }
        }

        return null;
    }

    /**
     * A validation failure is a 400, unless an HTTP exception that wraps it is a 422: a request payload mapped with
     * `validationFailedStatusCode: 422`. Any other status of the wrapper is ignored (`#[MapQueryString]` wraps in a
     * 404 by default, but a bad query is a 400), so it is never a server error either.
     */
    private static function validationStatus(\Throwable $exception): int
    {
        if ($exception instanceof HttpExceptionInterface && Response::HTTP_UNPROCESSABLE_ENTITY === $exception->getStatusCode()) {
            return Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return Response::HTTP_BAD_REQUEST;
    }

    private static function problemStatus(ProblemException $exception): int
    {
        foreach (self::PROBLEM_STATUSES as $kind => $status) {
            if ($exception instanceof $kind) {
                return $status;
            }
        }

        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
