<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function __construct(string $environment, bool $debug)
    {
        // The code states its type narrowing with \assert(), so assertions stay on in production too (app.ini). The error
        // handler of Symfony Runtime sets zend.assertions to the debug flag before it builds the kernel, which turns them
        // off without APP_DEBUG; -1 (compiled out in php.ini) cannot be changed at run time and stays as it is.
        if (0 <= (int) \ini_get('zend.assertions')) {
            ini_set('zend.assertions', '1');
        }

        parent::__construct($environment, $debug);
    }
}
