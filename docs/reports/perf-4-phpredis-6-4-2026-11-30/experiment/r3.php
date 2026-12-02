<?php
// #992 experiment: the cart limiter path with ONE Redis connection, not lazy, shared by the lock (RedisStore) and the
// pool (RedisAdapter), optionally persistent (pconnect), fail open on a failed connection.
// ?pdo=persistent|plain|none &host=<redis host> &rp=0|1 (persistent Redis) &m=shared|both (both: the lazy pair of today)
require '/app/vendor/autoload.php';

use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;

header('Content-Type: text/plain');
$pdo = $_GET['pdo'] ?? 'persistent';
if ('none' !== $pdo) {
    $d = new PDO('pgsql:host=pg;dbname=shop', 'shop', getenv('PGPW'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => 'persistent' === $pdo]);
    $d->query('select 1')->fetchColumn();
}
$dsn = 'redis://'.($_GET['host'] ?? 'pg').':6379?timeout=1&read_timeout=1'.('1' === ($_GET['rp'] ?? '0') ? '&persistent=1' : '');
$m = $_GET['m'] ?? 'shared';
$out = 'ok';
if ('shared' === $m) {
    try {
        $redis = RedisAdapter::createConnection($dsn);
    } catch (Throwable $e) {
        $redis = null;
        $out = 'open';
    }
    if (null !== $redis) {
        try {
            $lock = new LockFactory(new RedisStore($redis, 5.0))->createLock('k'.mt_rand(0, 999), 5);
            $lock->acquire(false);
            $pool = new RedisAdapter($redis);
            $item = $pool->getItem('x'.mt_rand(0, 999));
            $pool->save($item->set(1));
            $lock->release();
        } catch (Throwable $e) {
            $out = 'fail';
        }
    }
} else {
    try {
        $lock = new LockFactory(new RedisStore(RedisAdapter::createConnection($dsn, ['lazy' => true])))->createLock('k'.mt_rand(), 5);
        $lock->acquire(false);
        $lock->release();
    } catch (Throwable $e) {
    }
    $pool = new RedisAdapter(RedisAdapter::createConnection($dsn, ['lazy' => true]));
    $pool->getItem('x'.mt_rand());
}
echo $out, "\n";
