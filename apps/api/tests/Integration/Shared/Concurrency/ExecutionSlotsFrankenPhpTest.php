<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Concurrency;

use App\Tests\Support\Monotonic;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Places of the pod in the threads of a real FrankenPHP in classic mode, as the API runs (docs/features/overload-protection/spec.md,
 * R1, "Testy w zadaniach"): two requests at once with one place, and a request that dies of `memory_limit` while it holds
 * the place. The server is a separate FrankenPHP of the test with its own Caddyfile (no admin endpoint, four threads)
 * and a script that takes a place of {@see \App\Shared\Infrastructure\Concurrency\ExecutionSlots}.
 */
final class ExecutionSlotsFrankenPhpTest extends TestCase
{
    private string $root;
    private string $url;
    private Process $server;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/slots-frankenphp-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        $port = self::freePort();
        $this->url = "http://127.0.0.1:$port/";
        file_put_contents($this->root.'/index.php', self::script($this->root.'/slots', $this->root));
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
        new Process(['rm', '-rf', $this->root])->run();
    }

    public function testWithOnePlaceASecondRequestAtTheSameTimeIsRefusedAndTheNextOneAfterItRuns(): void
    {
        $holder = new Process(['curl', '-s', '--max-time', '20', $this->url.'?mode=hold']);
        $holder->start();
        $this->waitFor(fn (): bool => is_file($this->root.'/held'), 'the first request holds the place');

        self::assertSame('refused', $this->get('take'), 'a separate open of the place file in another thread is excluded');

        touch($this->root.'/release');
        $holder->wait();
        self::assertSame('ran', $holder->getOutput());
        self::assertSame('ran', $this->get('take'), 'the place of the finished request is free again');
    }

    public function testThePlaceOfARequestThatDiesOfTheMemoryLimitIsFreeForTheNextRequest(): void
    {
        $dead = $this->get('oom', $status);
        self::assertSame(500, $status, 'the request dies of the memory limit: '.$dead);

        // Every thread of the server, so a lock left open in any of them would show as a refusal.
        for ($i = 0; $i < 8; ++$i) {
            self::assertSame('ran', $this->get('take'), 'request '.$i.' after the fatal error');
        }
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

    private static function script(string $slots, string $root): string
    {
        $autoload = var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true);
        $slots = var_export($slots, true);
        $held = var_export($root.'/held', true);
        $release = var_export($root.'/release', true);

        return <<<PHP
            <?php
            require {$autoload};
            use App\\Shared\\Infrastructure\\Concurrency\\ExecutionSlots;
            use App\\Shared\\Infrastructure\\Concurrency\\NoFreeSlot;
            \$slots = new ExecutionSlots({$slots}, 1, 'search');
            \$mode = \$_GET['mode'] ?? 'take';
            try {
                echo \$slots->run(static function () use (\$mode): string {
                    if ('hold' === \$mode) {
                        touch({$held});
                        while (!file_exists({$release})) {
                            usleep(10000);
                        }
                    }
                    if ('oom' === \$mode) {
                        ini_set('memory_limit', '16M');
                        \$chunks = [];
                        while (true) {
                            \$chunks[] = str_repeat('x', 1 << 20);
                        }
                    }

                    return 'ran';
                });
            } catch (NoFreeSlot) {
                echo 'refused';
            }
            PHP;
    }
}
