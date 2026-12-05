<?php
// E3 only (mounted over public/index.php in a test container): the real kernel, and with the header X-E3 the request first
// opens a transaction on the connection of the application and takes pg_advisory_xact_lock(7), then: leave (the real
// request runs, the transaction is never ended), throw (an exception escapes the worker), fatal (memory exhausted),
// exit, hold (sleeps 2 s holding the lock: the lock is visible).
use App\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (array $context) {
    $kernel = new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);

    return new class($kernel) implements HttpKernelInterface, TerminableInterface {
        public function __construct(private Kernel $k) {}
        public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
        {
            $mode = $request->headers->get('X-E3');
            if (null !== $mode) {
                $this->k->boot();
                $c = $this->k->getContainer()->get('doctrine.dbal.default_connection');
                $c->beginTransaction();
                $c->executeQuery('select pg_advisory_xact_lock(7)');
                match ($mode) {
                    'throw' => throw new \RuntimeException('E3 escaped'),
                    'fatal' => (function () { ini_set('memory_limit', '64M'); $a = []; while (true) { $a[] = str_repeat('x', 1 << 20); } })(),
                    'exit' => exit(0),
                    'hold' => sleep(2),
                    default => null,
                };
            }
            return $this->k->handle($request, $type, $catch);
        }
        public function terminate(Request $request, Response $response): void { $this->k->terminate($request, $response); }
    };
};
