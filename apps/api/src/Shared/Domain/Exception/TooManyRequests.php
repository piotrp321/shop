<?php

declare(strict_types=1);

namespace App\Shared\Domain\Exception;

/**
 * The requester has too many operations of this kind in progress (e.g. active export jobs of a staff member): the HTTP
 * layer renders it as a 429 with the message as `detail`, so the message is written for the client in Polish.
 */
interface TooManyRequests extends ProblemException
{
}
