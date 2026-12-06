<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresFallbackSlots;
use App\Tests\Support\Monotonic;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * PERF-4 (docs/features/api-runtime/spec.md, R3, P5): with the persistent connection of a real FrankenPHP (classic mode,
 * as the API runs) the place of the fallback of the product list does not outlive a request that dies of `memory_limit`
 * while it holds the place. The server is a separate FrankenPHP of the test with four threads and a script that opens
 * the connection through the middleware of the application in web mode, and the locks are read from another session.
 */
final class PostgresFallbackSlotsFrankenPhpTest extends KernelTestCase
{
    private string $root;
    private string $url;
    private Process $server;
    private Connection $control;

    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $connection->getParams();
        // Outside the transaction of the test: a lock of the server must be visible, and it is another session anyway.
        $this->control = \Doctrine\DBAL\DriverManager::getConnection($params);

        $this->root = sys_get_temp_dir().'/fallback-frankenphp-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        $port = self::freePort();
        $this->url = "http://127.0.0.1:$port/";
        file_put_contents($this->root.'/index.php', self::script($params));
        file_put_contents($this->root.'/Caddyfile', <<<CADDY
            {
            	admin off
            	auto_https off
            	frankenphp {
            		num_threads 4
            	}
            }
            http://127.0.0.1:$port {
            	root * {$this->root}
            	php_server
            }
            CADDY);
        $this->server = new Process(['frankenphp', 'run', '--adapter', 'caddyfile', '--config', $this->root.'/Caddyfile']);
        $this->server->start();
        $this->waitFor(fn (): bool => 'ran' === $this->get('take'), 'the server answers');
    }

    protected function tearDown(): void
    {
        $this->server->stop(5);
        $this->control->close();
        new Process(['rm', '-rf', $this->root])->run();
        parent::tearDown();
    }

    public function testThePlaceOfARequestThatDiesOfTheMemoryLimitDoesNotOutliveIt(): void
    {
        $dead = $this->get('oom', $status);
        self::assertSame(500, $status, 'the request dies of the memory limit: '.$dead);

        self::assertSame(0, $this->advisoryLocks(), 'no session of the server keeps the place');
        // Every thread of the server, so a place left on the connection of any of them would show as a refusal.
        for ($i = 0; $i < 8; ++$i) {
            self::assertSame('ran', $this->get('take'), 'request '.$i.' after the fatal error');
        }
        self::assertSame(0, $this->advisoryLocks());
    }

    private function advisoryLocks(): int
    {
        $count = $this->control->fetchOne(
            "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND classid = ?",
            [PostgresFallbackSlots::LOCK_NAMESPACE],
        );
        \assert(\is_int($count));

        return $count;
    }

    /**
     * @param-out int $status
     */
    private function get(string $mode, ?int &$status = null): string
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $body = @file_get_contents($this->url.'?mode='.$mode, false, $context);
        $status = isset($http_response_header[0]) && 1 === preg_match('/ (\d{3})/', $http_response_header[0], $m) ? (int) $m[1] : 0;

        return false === $body ? '' : $body;
    }

    private function waitFor(\Closure $condition, string $what): void
    {
        $deadline = Monotonic::seconds() + 10;
        while (Monotonic::seconds() < $deadline) {
            if ($condition()) {
                return;
            }
            usleep(50_000);
        }
        self::fail("Waited 10 s in vain: $what. Server output: ".$this->server->getOutput().$this->server->getErrorOutput());
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        \assert(false !== $socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function script(array $params): string
    {
        $autoload = var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true);
        $params = var_export($params, true);

        return <<<PHP
            <?php
            require {$autoload};
            use App\\Catalog\\Application\\Query\\ProductListBusy;
            use App\\Catalog\\Infrastructure\\Persistence\\Doctrine\\PostgresFallbackSlots;
            use App\\Shared\\Infrastructure\\Persistence\\Timeout\\DatabaseTimeouts;
            use App\\Shared\\Infrastructure\\Persistence\\Timeout\\TimeoutMiddleware;
            use Doctrine\\DBAL\\Configuration;
            use Doctrine\\DBAL\\DriverManager;

            \$limits = ['statement' => 0, 'idle_in_transaction' => 0, 'lock' => 0];
            \$timeouts = new DatabaseTimeouts(
                array_fill_keys(['console', 'http', 'http_long', 'worker', 'migration'], \$limits),
                [],
                [],
            );
            \$timeouts->startRequest('some_route');
            \$configuration = new Configuration();
            \$configuration->setMiddlewares([new TimeoutMiddleware(\$timeouts, true)]);
            \$connection = DriverManager::getConnection({$params}, \$configuration);
            \$slots = new PostgresFallbackSlots(\$connection, 1);
            \$mode = \$_GET['mode'] ?? 'take';
            try {
                echo \$slots->run(static function () use (\$mode, \$connection): string {
                    if ('oom' === \$mode) {
                        ini_set('memory_limit', '16M');
                        \$chunks = [];
                        while (true) {
                            \$chunks[] = str_repeat('x', 1 << 20);
                        }
                    }

                    return 'ran';
                });
            } catch (ProductListBusy) {
                echo 'refused';
            }
            PHP;
    }
}
