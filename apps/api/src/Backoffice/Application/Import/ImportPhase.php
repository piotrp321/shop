<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

/**
 * The two passes of a job over its file (I2): the validation, then, after the approval, the execution.
 */
enum ImportPhase: string
{
    case Validation = 'validation';
    case Execution = 'execution';
}
