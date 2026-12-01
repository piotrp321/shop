<?php
// #992: does pconnect survive between requests of one FrankenPHP thread? ?w=raw|sym
require '/app/vendor/autoload.php';
header('Content-Type: text/plain');
if ('raw' === ($_GET['w'] ?? 'raw')) {
    $r = new Redis();
    $r->pconnect('redis', 6379, 1.0, 'p992');
} else {
    $r = Symfony\Component\Cache\Adapter\RedisAdapter::createConnection('redis://redis:6379?timeout=1&read_timeout=1&persistent=1');
}
echo 'client=', $r->client('id'), ' pooling=', ini_get('redis.pconnect.pooling_enabled'), ' tid=', getmypid(), ' zts=', PHP_ZTS, "\n";
