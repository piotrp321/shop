<?php
// #992 stale replies on a persistent connection. ?a=slow: BLPOP 1 s under read_timeout 0.3 s, the read times out with the
// reply still due (caught, the request ends normally). ?a=fatal: BLPOP 2 s under read_timeout 5 s and
// max_execution_time 1 s. ?a=use: SET and GET a fresh value; prints ok or STALE and the client id.
require '/app/vendor/autoload.php';
use Symfony\Component\Cache\Adapter\RedisAdapter;
header('Content-Type: text/plain');
$a = $_GET['a'] ?? 'use';
$rt = 'slow' === $a ? '0.3' : '5';
$redis = RedisAdapter::createConnection('redis://redis:6379?timeout=1&read_timeout='.$rt.'&persistent=1');
if ('slow' === $a) {
    try { $redis->blPop(['r7-never'], 1); echo "no-timeout\n"; } catch (Throwable $e) { echo 'timeout: ', $e->getMessage(), "\n"; }
    exit;
}
if ('fatal' === $a) { set_time_limit(1); $t = microtime(true); $redis->blPop(['r7-never'], 2); echo 'survived ', round(microtime(true) - $t, 2), "\n"; exit; }
$v = bin2hex(random_bytes(4));
$s = $redis->set('r7-key', $v);
$got = $redis->get('r7-key');
echo ($got === $v && true === $s ? 'ok' : 'STALE set='.var_export($s, true).' got='.var_export($got, true).' want='.$v), ' client=', $redis->client('id'), "\n";
