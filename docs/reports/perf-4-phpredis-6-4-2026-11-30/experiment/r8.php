<?php
// #992 stale replies, one DSN for every request (read_timeout 1 s). ?a=slow: BLPOP 3 s, the read times out after 1 s
// with the reply due at 3 s (caught). ?a=to: read_timeout from a reused pooled connection: BLPOP 2 s, prints the time.
// ?a=use: SET and GET a fresh value; ok or STALE, the client id.
require '/app/vendor/autoload.php';
use Symfony\Component\Cache\Adapter\RedisAdapter;
header('Content-Type: text/plain');
$a = $_GET['a'] ?? 'use';
$redis = RedisAdapter::createConnection('redis://redis:6379?timeout=1&read_timeout=1&persistent=1');
if ('slow' === $a) {
    $t = microtime(true);
    try { $redis->blPop(['r8-never'], 3); echo "no-timeout\n"; } catch (Throwable $e) { echo 'timeout after ', round(microtime(true) - $t, 2), ': ', $e->getMessage(), "\n"; }
    exit;
}
$v = bin2hex(random_bytes(4));
try { $s = $redis->set('r8-key', $v); $got = $redis->get('r8-key'); } catch (Throwable $e) { echo 'error: ', $e->getMessage(), "\n"; exit; }
echo ($got === $v && true === $s ? 'ok' : 'STALE set='.var_export($s, true).' got='.var_export($got, true).' want='.$v), ' client=', $redis->client('id'), "\n";
