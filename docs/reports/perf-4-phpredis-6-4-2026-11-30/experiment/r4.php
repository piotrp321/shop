<?php
// #992: does a persistent phpredis connection carry the state of a request that died mid-call to the next request of
// the thread? ?a=die: BLPOP 3 s on a persistent connection under max_execution_time 1 s (fatal while the reply is
// pending). ?a=use: SET then GET a fresh value on the persistent connection; prints the value read and the client id.
require '/app/vendor/autoload.php';
use Symfony\Component\Cache\Adapter\RedisAdapter;
header('Content-Type: text/plain');
$a = $_GET['a'] ?? 'use';
$redis = RedisAdapter::createConnection('redis://redis:6379?timeout=1&read_timeout=5&persistent=1');
if ('die' === $a) {
    set_time_limit(1);
    $redis->blPop(['r4-never'], 3);
    echo "survived\n";
    exit;
}
$v = bin2hex(random_bytes(4));
$redis->set('r4-key', $v);
$got = $redis->get('r4-key');
echo ($got === $v ? 'ok' : 'STALE got='.var_export($got, true).' want='.$v), ' client=', $redis->client('id'), "\n";
